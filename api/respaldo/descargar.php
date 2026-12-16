<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/permisos.php';
require_once __DIR__ . '/../../scripts/almacen_respaldo.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if (!isset($_SESSION['usuario']) || !esAdministradorOGerente()) {
    http_response_code(isset($_SESSION['usuario']) ? 403 : 401);
    exit('Acceso no autorizado.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}
session_write_close();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    http_response_code(400);
    exit('Identificador no válido.');
}
try {
    $consulta = $pdo->prepare("SELECT referencia FROM public.respaldo
        WHERE id_respaldo = :id AND estado = 'EXITOSO'");
    $consulta->execute(['id' => $id]);
    $referencia = (string)$consulta->fetchColumn();
    if (!vmmReferenciaValida($referencia)) {
        http_response_code(404);
        exit('No hay una copia descargable para este registro.');
    }
    vmmStorage('bucket');
    $archivo = vmmDescargaVerificada($referencia);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . vmmNombreDescarga($referencia) . '"');
    header('Content-Length: ' . fstat($archivo)['size']);
    fpassthru($archivo);
    fclose($archivo);
} catch (Throwable $e) {
    http_response_code(502);
    exit('No se pudo recuperar y verificar la copia. Revisá el almacenamiento.');
}
