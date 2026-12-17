<?php

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/permisos.php";

header("Content-Type: application/json; charset=UTF-8");


/*
|--------------------------------------------------------------------------
| Verificar sesión
|--------------------------------------------------------------------------
*/

if (!isset($_SESSION["usuario"])) {

    http_response_code(401);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Sesión no válida."
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| Verificar rol (Administrador o Gerente General)
|--------------------------------------------------------------------------
*/

if (!esAdministradorOGerente()) {

    http_response_code(403);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Acceso no autorizado."
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| Verificar método
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] !== "GET") {

    http_response_code(405);

    echo json_encode([
        "exito" => false,
        "mensaje" => "Método no permitido."
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| Consultar usuarios
|--------------------------------------------------------------------------
*/

try {

    $sql = "
        SELECT
            u.id_usuario,
            u.nombre,
            u.apellido,
            u.correo,
            u.estado,
            u.ultimo_acceso,
            u.intentos_fallidos,
            u.bloqueado_hasta,
            r.id_rol,
            r.nombre AS rol,
            COALESCE((
                SELECT jsonb_agg(jsonb_build_object('id', t.id_tienda, 'nombre', t.nombre) ORDER BY t.nombre)
                FROM tienda t
                WHERE t.estado AND EXISTS (
                    SELECT 1 FROM usuario_tienda ut
                    WHERE ut.id_usuario = u.id_usuario AND ut.id_tienda = t.id_tienda AND ut.estado
                )
            ), '[]'::jsonb) AS tiendas
        FROM usuario u
        INNER JOIN rol r
            ON r.id_rol = u.id_rol
        ORDER BY u.id_usuario ASC
    ";

    $consulta = $pdo->query($sql);

    $usuarios = $consulta->fetchAll(PDO::FETCH_ASSOC);
    foreach ($usuarios as $indice => $usuario) {
        $usuarios[$indice]['tiendas'] = json_decode($usuario['tiendas'], true);
    }


    echo json_encode([
        "exito" => true,
        "usuarios" => $usuarios
    ]);

} catch (PDOException $e) {

    http_response_code(500);

    echo json_encode([
        "exito" => false,
        "mensaje" => "No fue posible consultar los usuarios."
    ]);
}