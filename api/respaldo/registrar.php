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

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "success" => false,
        "message" => "Método no permitido."
    ]);

    exit;
}

if (empty($_SESSION['csrf_respaldo']) || !hash_equals($_SESSION['csrf_respaldo'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Actualizá la página y volvé a intentar.']);
    exit;
}

require_once __DIR__ . '/../../scripts/registrar_respaldo.php';
try {
    $usuario = (int)$_SESSION['usuario']['id_usuario'];
    $ip = function_exists('obtenerIpCliente') ? obtenerIpCliente() : ($_SERVER['REMOTE_ADDR'] ?? null);
    session_write_close();
    $resultado = vmmEjecutarRespaldo($pdo, compact('host', 'port', 'dbname', 'user', 'password'), $usuario, $ip);
    if (!$resultado['success']) {
        http_response_code(!empty($resultado['ocupado']) ? 409 : 500);
        echo json_encode(['success' => false, 'message' => $resultado['error']]);
        exit;
    }
    unset($resultado['ruta']);
    echo json_encode($resultado + ['message' => 'Copia cifrada y verificada.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No fue posible registrar el respaldo. Revisá el historial.']);
}
