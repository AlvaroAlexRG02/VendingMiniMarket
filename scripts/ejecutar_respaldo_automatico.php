<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/registrar_respaldo.php';

try {
    $resultado = vmmEjecutarRespaldo($pdo, compact('host', 'port', 'dbname', 'user', 'password'));
    if (!$resultado['success']) {
        fwrite(STDERR, $resultado['error'] . PHP_EOL);
        exit(1);
    }
    fwrite(STDOUT, "VMM_RESPALDO_VERIFICADO\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Falló el registro del respaldo. Revise el historial y Storage.\n");
    exit(1);
}
