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

require_once __DIR__ . '/../../scripts/almacen_respaldo.php';
header('Cache-Control: no-store');

try {
    $pdo->exec("SET TIME ZONE 'America/Costa_Rica'");

    $consulta = $pdo->query("
        SELECT
            r.id_respaldo,
            r.id_usuario,
            CONCAT(
                u.nombre,
                ' ',
                COALESCE(u.apellido, '')
            ) AS usuario,
            r.tipo,
            to_char(r.fecha_inicio::timestamptz, 'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM') AS fecha_inicio,
            r.fecha_fin,
            r.estado,
            r.cobertura,
            r.referencia,
            r.fecha_registro
        FROM respaldo r
        LEFT JOIN usuario u
            ON u.id_usuario = r.id_usuario
        ORDER BY r.fecha_inicio DESC, r.id_respaldo DESC
    ");

    $respaldos = $consulta->fetchAll(PDO::FETCH_ASSOC);
    foreach ($respaldos as &$fila) {
        $ref = (string)$fila['referencia'];
        $fila['usuario'] = $fila['tipo'] === 'AUTOMATICO' ? 'Sistema' : (trim($fila['usuario']) ?: '—');
        $fila['archivo'] = null;
        $fila['local'] = $fila['estado'] === 'EXITOSO' && str_starts_with($ref, 'respaldo/archivos/');
        if ($fila['estado'] === 'EXITOSO' && vmmReferenciaValida($ref)) {
            $fila['archivo'] = vmmNombreDescarga($ref);
        }
        unset($fila['referencia']);
    }
    unset($fila);

    echo json_encode([
        "success" => true,
        "data" => $respaldos
    ]);

} catch (PDOException $e) {

    error_log(
        "Error en api/respaldo/listar.php: " .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "No fue posible consultar los respaldos."
    ]);
}
