<?php

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/session.php";

header("Content-Type: application/json; charset=UTF-8");

function booleanoPostgresAuth(mixed $valor): bool
{
    return in_array($valor, [true, 1, "1", "t", "true"], true);
}

/**
 * Registra en bitacora_auditoria cada intento de inicio de sesión
 * (exitoso o fallido). No debe impedir el inicio de sesión si el
 * registro falla, por lo que cualquier error solo se escribe en el
 * log de PHP.
 */
function registrarIntentoLogin(
    PDO $pdo,
    ?int $idUsuario,
    string $correoIntentado,
    bool $exitoso,
    string $motivo = ""
): void {
    try {
        $sql = "
            INSERT INTO bitacora_auditoria (
                id_usuario,
                entidad,
                accion,
                valor_nuevo,
                resultado,
                ip_origen,
                fecha
            )
            VALUES (
                :id_usuario,
                'USUARIO',
                'INICIO_SESION',
                CAST(:valor_nuevo AS JSONB),
                :resultado,
                :ip_origen,
                NOW()
            )
        ";

        $pdo->prepare($sql)->execute([
            ":id_usuario" => $idUsuario,
            ":valor_nuevo" => json_encode(
                array_filter([
                    "correo" => $correoIntentado,
                    "motivo" => $motivo !== "" ? $motivo : null,
                ]),
                JSON_UNESCAPED_UNICODE
            ),
            ":resultado" => $exitoso ? "EXITOSO" : "FALLIDO",
            ":ip_origen" => obtenerIpCliente(),
        ]);
    } catch (Throwable $e) {
        error_log(
            "No fue posible registrar el intento de inicio de sesión: " .
            $e->getMessage()
        );
    }
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Método no permitido."
    ]);

    exit;
}

$datos = json_decode(file_get_contents("php://input"), true);

$correo = trim($datos["correo"] ?? "");
$contrasena = $datos["contrasena"] ?? "";
$recordarme = !empty($datos["recordarme"]);

if ($correo === "" || $contrasena === "") {
    http_response_code(400);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Debe ingresar el correo y la contraseña."
    ]);

    exit;
}

try {

    $sql = "
        SELECT
            u.id_usuario,
            u.id_rol,
            u.nombre,
            u.apellido,
            u.correo,
            u.password_hash,
            u.estado,
            u.debe_cambiar_contrasena,
            u.origen_cambio_contrasena,
            u.intentos_fallidos,
            u.bloqueado_hasta,
            r.nombre AS rol_nombre,
            r.estado AS rol_estado
        FROM usuario u
        INNER JOIN rol r
            ON r.id_rol = u.id_rol
        WHERE LOWER(u.correo) = LOWER(:correo)
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ":correo" => $correo
    ]);

    $usuario = $stmt->fetch();

    /*
     * Mensaje genérico para no revelar si
     * el correo existe o no.
     */
    if (!$usuario) {
        registrarIntentoLogin($pdo, null, $correo, false, "Correo no encontrado");

        http_response_code(401);

        echo json_encode([
            "exito" => false,
            "mensaje" => "Las credenciales ingresadas no son válidas."
        ]);

        exit;
    }

    /*
     * Verificar si la cuenta está activa.
     */
    if (!booleanoPostgresAuth($usuario["estado"]) || !booleanoPostgresAuth($usuario["rol_estado"])) {
        registrarIntentoLogin($pdo, (int)$usuario["id_usuario"], $correo, false, "Cuenta o rol inactivo");

        http_response_code(401);

        echo json_encode([
            "exito" => false,
            "mensaje" => "Las credenciales ingresadas no son válidas."
        ]);

        exit;
    }

    if (
        $usuario["bloqueado_hasta"] !== null &&
        strtotime($usuario["bloqueado_hasta"]) <= time()
    ) {

        $sqlDesbloqueo = "
            UPDATE usuario
            SET
                intentos_fallidos = 0,
                bloqueado_hasta = NULL
            WHERE id_usuario = :id_usuario
        ";

        $stmtDesbloqueo = $pdo->prepare($sqlDesbloqueo);

        $stmtDesbloqueo->execute([
            ":id_usuario" => $usuario["id_usuario"]
        ]);

        $usuario["intentos_fallidos"] = 0;
        $usuario["bloqueado_hasta"] = null;
    }

    /*
     * Verificar si la cuenta está temporalmente bloqueada.
     */
    if (
        $usuario["bloqueado_hasta"] !== null &&
        strtotime($usuario["bloqueado_hasta"]) > time()
    ) {
        registrarIntentoLogin($pdo, (int)$usuario["id_usuario"], $correo, false, "Cuenta bloqueada temporalmente");

        http_response_code(401);

        echo json_encode([
            "exito" => false,
            "mensaje" => "Las credenciales ingresadas no son válidas."
        ]);

        exit;
    }

    /*
     * Verificar contraseña.
     */
   if (!password_verify($contrasena, $usuario["password_hash"])) {

    /*
     * Máximo de intentos permitidos.
     */
    $maximoIntentos = 5;

    /*
     * Duración provisional del bloqueo.
     * Si el requisito del proyecto establece otro tiempo,
     * solo debemos modificar este valor.
     */
    $minutosBloqueo = 15;

    /*
     * El valor actual de intentos_fallidos viene de la BD.
     * Sumamos 1 por el intento actual.
     */
    $nuevosIntentos = (int)$usuario["intentos_fallidos"] + 1;

    if ($nuevosIntentos >= $maximoIntentos) {

        $sqlIntento = "
            UPDATE usuario
            SET
                intentos_fallidos = :intentos,
                bloqueado_hasta = NOW() + (:minutos * INTERVAL '1 minute')
            WHERE id_usuario = :id_usuario
        ";

        $stmtIntento = $pdo->prepare($sqlIntento);

        $stmtIntento->execute([
            ":intentos" => $nuevosIntentos,
            ":minutos" => $minutosBloqueo,
            ":id_usuario" => $usuario["id_usuario"]
        ]);

    } else {

        $sqlIntento = "
            UPDATE usuario
            SET intentos_fallidos = :intentos
            WHERE id_usuario = :id_usuario
        ";

        $stmtIntento = $pdo->prepare($sqlIntento);

        $stmtIntento->execute([
            ":intentos" => $nuevosIntentos,
            ":id_usuario" => $usuario["id_usuario"]
        ]);
    }

    registrarIntentoLogin($pdo, (int)$usuario["id_usuario"], $correo, false, "Contraseña incorrecta");

    http_response_code(401);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Las credenciales ingresadas no son válidas."
    ]);

    exit;
}

    /*
     * Regenerar el identificador de sesión
     * después de una autenticación exitosa.
     */
    session_regenerate_id(true);

    /*
     * HU de login: si el usuario marcó "Recordarme", la sesión
     * debe sobrevivir al cierre del navegador por un tiempo más
     * largo (30 días). Por defecto la cookie de sesión expira al
     * cerrar el navegador (ver config/session.php), así que aquí
     * reenviamos la misma cookie con un vencimiento extendido.
     */
    if ($recordarme) {
        $parametrosCookie = session_get_cookie_params();

        setcookie(session_name(), session_id(), [
            "expires" => time() + 60 * 60 * 24 * 30,
            "path" => $parametrosCookie["path"],
            "domain" => $parametrosCookie["domain"],
            "secure" => $parametrosCookie["secure"],
            "httponly" => $parametrosCookie["httponly"],
            "samesite" => $parametrosCookie["samesite"],
        ]);
    }

    /*
     * Guardar información mínima del usuario
     * en la sesión.
     */
    $_SESSION["usuario"] = [
        "id_usuario" => $usuario["id_usuario"],
        "id_rol" => $usuario["id_rol"],
        "nombre" => $usuario["nombre"],
        "apellido" => $usuario["apellido"],
        "correo" => $usuario["correo"],
        "rol" => $usuario["rol_nombre"],
        "debe_cambiar_contrasena" => booleanoPostgresAuth($usuario["debe_cambiar_contrasena"]),
        "origen_cambio_contrasena" => $usuario["origen_cambio_contrasena"]
    ];

    /*
     * Rol visible para el JS del menú lateral (ver config/session.php):
     * se envía ya en el login para que las pantallas .html también
     * oculten las opciones sin acceso desde la primera carga.
     */
    setcookie("vm_rol", (string)(int)$usuario["id_rol"], [
        "path" => "/",
        "samesite" => "Lax",
    ]);

    /*
     * Actualizar información de acceso.
     */
    $sqlActualizar = "
        UPDATE usuario
        SET
            ultimo_acceso = NOW(),
            intentos_fallidos = 0,
            bloqueado_hasta = NULL
        WHERE id_usuario = :id_usuario
    ";

    $stmtActualizar = $pdo->prepare($sqlActualizar);

    $stmtActualizar->execute([
        ":id_usuario" => $usuario["id_usuario"]
    ]);

    registrarIntentoLogin($pdo, (int)$usuario["id_usuario"], $correo, true);

    echo json_encode([
        "exito" => true,
        "mensaje" => "Inicio de sesión exitoso.",
        "usuario" => $_SESSION["usuario"],
        "debe_cambiar_contrasena" => $_SESSION["usuario"]["debe_cambiar_contrasena"]
    ]);

} catch (PDOException $e) {

    http_response_code(500);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Ocurrió un error al procesar el inicio de sesión."
    ]);
}