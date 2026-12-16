<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../scripts/registrar_respaldo.php';

function comprobar(bool $cumple, string $mensaje): void
{
    if (!$cumple) {
        throw new RuntimeException($mensaje);
    }
}

// El test crea dos bases efímeras dentro de un clúster temporal en loopback.
$dir = (string)getenv('PRUEBA_VMM');
comprobar(str_starts_with($dir, '/tmp/vmm-') && is_dir($dir) && file_exists($dir . '/data/PG_VERSION'), 'Falta el clúster de prueba.');
$port = (int)getenv('PGPORT');
$pdo = new PDO("pgsql:host=127.0.0.1;port=$port;dbname=origen;sslmode=require", 'vmmtest', getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("
    CREATE TABLE public.usuario(id_usuario serial PRIMARY KEY, nombre text);
    INSERT INTO public.usuario (nombre) VALUES ('Ejemplo');
    CREATE TABLE public.respaldo(id_respaldo serial PRIMARY KEY, id_usuario integer,
        tipo text, fecha_inicio timestamptz, fecha_fin timestamptz, estado text,
        cobertura text, referencia varchar(100), observaciones text);
    CREATE TABLE public.bitacora_auditoria(id_usuario integer, id_tienda integer, entidad text,
        accion text, valor_anterior jsonb, valor_nuevo jsonb, resultado text, ip_origen inet, fecha timestamptz);
");
$conexion = ['host'=>'127.0.0.1', 'port'=>$port, 'dbname'=>'origen', 'user'=>'vmmtest', 'password'=>getenv('PGPASSWORD')];
$sql = $dir . '/origen.sql';
$zip = $dir . '/copia.zip';
$clave = bin2hex(random_bytes(20));
vmmVolcarSQL($sql, $conexion);
vmmCrearZip($sql, $zip, $clave);
$paquete = new ZipArchive();
comprobar($paquete->open($zip) === true, 'ZIP ilegible.');
comprobar(@$paquete->getFromName('vending.sql') === false, 'El SQL se abre sin clave.');
$paquete->setPassword($clave);
$contenido = $paquete->getFromName('vending.sql');
comprobar(is_string($contenido) && $contenido === file_get_contents($sql), 'Datos distintos.');
file_put_contents($dir . '/restaurar.sql', $contenido);
$paquete->close();
$ref = VMM_BUCKET . '/20260101001500-' . hash_file('sha256', $zip) . '.zip';
comprobar(vmmReferenciaValida($ref) && !vmmReferenciaValida('../' . $ref), 'Ruta inesperada.');
comprobar(vmmNombreDescarga($ref) === 'VendingMiniMarket-20260101-001500.zip', 'Nombre de ZIP incorrecto.');
vmmRegistrarResultado($pdo, '2026-01-01 00:15:00-06', null, null, [
    'success'=>true, 'ruta'=>$ref, 'archivo'=>vmmNombreDescarga($ref), 'tamano'=>filesize($zip),
]);
putenv('VMM_STORAGE_KEY');
$fallo = vmmEjecutarRespaldo($pdo, $conexion, 1, '127.0.0.1');
comprobar(!$fallo['success'], 'Sin almacenamiento no puede haber éxito.');
comprobar((int)$pdo->query("SELECT COUNT(*) FROM public.respaldo WHERE tipo='AUTOMATICO' AND estado='EXITOSO'")->fetchColumn() === 1, 'Falta el automático.');
comprobar((int)$pdo->query("SELECT COUNT(*) FROM public.respaldo WHERE tipo='MANUAL' AND estado='FALLIDO' AND referencia IS NULL")->fetchColumn() === 1, 'Falta el fallo manual.');
comprobar((int)$pdo->query("SELECT COUNT(*) FROM public.bitacora_auditoria")->fetchColumn() === 2, 'Falta la bitácora.');
echo "OK. Volcado, cifrado, historial y bitácora en una base temporal.\n";
