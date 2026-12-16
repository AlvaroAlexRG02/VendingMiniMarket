<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/permisos.php";

header("Content-Type: application/json; charset=UTF-8");

if (!isset($_SESSION["usuario"])) {
    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Sesión no válida."
    ]);

    exit;
}

if (!esAdministradorOGerente()) {
    http_response_code(403);

    echo json_encode([
        "success" => false,
        "message" => "Acceso no autorizado."
    ]);

    exit;
}

try {

    /*
     * Usuarios que aparecen en la bitácora.
     *
     * Las cuentas activas van primero. Las desactivadas (por ejemplo, las
     * cuentas de prueba) se conservan para no perder la auditoría, pero van
     * al final y marcadas como "(inactivo)". Si dos cuentas tienen el mismo
     * nombre, se agrega el correo para poder distinguirlas.
     */
    $consultaUsuarios = $pdo->query("
        WITH usuarios_bitacora AS (
            SELECT
                u.id_usuario,
                BTRIM(CONCAT(u.nombre, ' ', COALESCE(u.apellido, ''))) AS nombre,
                u.correo,
                u.estado
            FROM usuario u
            WHERE EXISTS (
                SELECT 1
                FROM bitacora_auditoria b
                WHERE b.id_usuario = u.id_usuario
            )
        )
        SELECT
            id_usuario,
            nombre
                || CASE
                       WHEN COUNT(*) OVER (PARTITION BY LOWER(nombre)) > 1
                       THEN ' (' || correo || ')'
                       ELSE ''
                   END
                || CASE WHEN estado THEN '' ELSE ' (inactivo)' END AS usuario
        FROM usuarios_bitacora
        ORDER BY estado DESC, LOWER(nombre) ASC, correo ASC
    ");

    $usuarios = $consultaUsuarios->fetchAll();


    /*
     * Módulos/entidades registrados.
     */
    $consultaEntidades = $pdo->query("
        SELECT DISTINCT entidad
        FROM bitacora_auditoria
        WHERE entidad IS NOT NULL
          AND entidad <> ''
        ORDER BY entidad ASC
    ");

    $entidades = $consultaEntidades->fetchAll();


    /*
     * Acciones registradas.
     */
    $consultaAcciones = $pdo->query("
        SELECT DISTINCT accion
        FROM bitacora_auditoria
        WHERE accion IS NOT NULL
          AND accion <> ''
        ORDER BY accion ASC
    ");

    $acciones = $consultaAcciones->fetchAll();


    echo json_encode([
        "success" => true,
        "usuarios" => $usuarios,
        "entidades" => $entidades,
        "acciones" => $acciones
    ]);

} catch (PDOException $e) {

    error_log(
        "Error en api/bitacora/opciones.php: " .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "No fue posible cargar las opciones de los filtros."
    ]);
}