<?php
declare(strict_types=1);
require_once __DIR__ . '/almacen_respaldo.php';

// El ZIP contiene solamente el esquema public de la aplicación y sus datos.
function vmmCrearZip(string $sql, string $zip, string $clave): void
{
    if (strlen($clave) < 24 || !class_exists('ZipArchive')
        || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
        throw new RuntimeException('Se requiere ZIP con AES-256 y una clave de al menos 24 caracteres.');
    }
    $paquete = new ZipArchive();
    if ($paquete->open($zip, ZipArchive::CREATE | ZipArchive::EXCL) !== true
        || !$paquete->addFile($sql, 'vending.sql')
        || !$paquete->setEncryptionName('vending.sql', ZipArchive::EM_AES_256, $clave)
        || !$paquete->close()) {
        throw new RuntimeException('No se pudo cifrar el archivo.');
    }
    $verificar = new ZipArchive();
    if ($verificar->open($zip, ZipArchive::RDONLY) !== true
        || ($verificar->statIndex(0)['encryption_method'] ?? null) !== ZipArchive::EM_AES_256
        || !$verificar->setPassword($clave) || !($contenido = $verificar->getStream('vending.sql'))) {
        throw new RuntimeException('No fue posible abrir el ZIP cifrado.');
    }
    $hash = hash_init('sha256');
    $bytes = hash_update_stream($hash, $contenido);
    fclose($contenido);
    $verificar->close();
    if (!$bytes || $bytes !== filesize($sql) || !hash_equals(hash_file('sha256', $sql), hash_final($hash))) {
        throw new RuntimeException('El contenido del ZIP no coincide con el SQL.');
    }
}

function vmmVolcarSQL(string $ruta, array $conexion): void
{
    $programa = getenv('VMM_PG_DUMP') ?: 'pg_dump';
    $entorno = [
        'PATH' => (string)getenv('PATH'),
        'PGHOST' => (string)$conexion['host'],
        'PGPORT' => (string)$conexion['port'],
        'PGDATABASE' => (string)$conexion['dbname'],
        'PGUSER' => (string)$conexion['user'],
        'PGPASSWORD' => (string)$conexion['password'],
        'PGSSLMODE' => 'require',
        'PGCONNECT_TIMEOUT' => '20',
    ];
    if (PHP_OS_FAMILY === 'Windows') {
        $entorno['SystemRoot'] = (string)getenv('SystemRoot');
    }
    // No pasar contraseñas como argumentos ni ejecutar un intérprete de shell.
    $comando = [$programa, '--no-password', '--format=plain', '--schema=public',
        '--no-owner', '--no-privileges', '--no-tablespaces', '--lock-wait-timeout=30s', '--file=' . $ruta];
    $proceso = proc_open($comando, [0 => ['pipe', 'r'], 1 => ['file', $ruta . '.log', 'a'],
        2 => ['file', $ruta . '.log', 'a']], $pipes, null, $entorno);
    if (!is_resource($proceso)) {
        throw new RuntimeException('El servidor no pudo iniciar pg_dump.');
    }
    fclose($pipes[0]);
    $codigo = proc_close($proceso);
    clearstatcache(true, $ruta);
    if ($codigo !== 0 || !is_file($ruta) || filesize($ruta) === 0) {
        throw new RuntimeException('Falló pg_dump. Revise la instalación, la versión y la conexión.');
    }
    // Una conexión a un esquema equivocado tampoco debe producir un éxito.
    $tablas = ['respaldo' => false, 'bitacora_auditoria' => false, 'usuario' => false];
    // pg_dump --schema=public puede pedir CREATE SCHEMA public en una base
    // donde ya existe. Adaptar exclusivamente la cabecera, nunca los datos de COPY.
    $entrada = fopen($ruta, 'rb');
    $cabecera = true;
    $ajustar = null;
    while (($linea = fgets($entrada, 65536)) !== false) {
        if ($cabecera && rtrim($linea, "\r\n") === 'CREATE SCHEMA public;') {
            $ajustar = ftell($entrada) - strlen($linea);
        }
        if (str_starts_with($linea, 'CREATE ') || str_starts_with($linea, 'COPY ')) {
            $cabecera = false;
        }
        if (preg_match('/^CREATE TABLE public\.(respaldo|bitacora_auditoria|usuario) \(/', $linea, $m)) {
            $tablas[$m[1]] = true;
        }
    }
    if ($ajustar !== null) {
        // Insertar IF NOT EXISTS sin cargar el volcado completo en memoria.
        $pos = $ajustar + strlen('CREATE SCHEMA ');
        $nuevo = fopen($ruta . '.ajuste', 'xb');
        rewind($entrada);
        if (stream_copy_to_stream($entrada, $nuevo, $pos) !== $pos
            || fwrite($nuevo, 'IF NOT EXISTS ') !== strlen('IF NOT EXISTS ')
            || stream_copy_to_stream($entrada, $nuevo) !== filesize($ruta) - $pos) {
            throw new RuntimeException('No fue posible preparar el SQL para restauración.');
        }
        fclose($nuevo);
    }
    fclose($entrada);
    if ($ajustar !== null && !rename($ruta . '.ajuste', $ruta)) {
        throw new RuntimeException('No fue posible finalizar el SQL.');
    }
    clearstatcache(true, $ruta);
    if (in_array(false, $tablas, true)) {
        throw new RuntimeException('El volcado no contiene las tablas esperadas del proyecto.');
    }
}

function vmmGenerarRespaldo(array $conexion): array
{
    $dir = sys_get_temp_dir() . '/vmm-' . bin2hex(random_bytes(12));
    $sql = $dir . '/vending.sql';
    $zip = $dir . '/respaldo.zip';
    try {
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('No se pudo crear el directorio temporal.');
        }
        vmmStorage('bucket');
        vmmVolcarSQL($sql, $conexion);
        vmmCrearZip($sql, $zip, (string)getenv('VMM_ZIP_KEY'));
        $fecha = (new DateTimeImmutable('now', new DateTimeZone('America/Costa_Rica')))->format('YmdHis');
        $referencia = VMM_BUCKET . '/' . $fecha . '-' . hash_file('sha256', $zip) . '.zip';
        $entrada = fopen($zip, 'rb');
        try {
            vmmStorage('subir', $referencia, $entrada);
        } finally {
            fclose($entrada);
        }
        fclose(vmmDescargaVerificada($referencia));
        return ['success' => true, 'archivo' => vmmNombreDescarga($referencia),
            'ruta' => $referencia, 'tamano' => filesize($zip)];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e instanceof RuntimeException
            ? $e->getMessage() : 'Error interno al crear o verificar la copia.'];
    } finally {
        foreach ([$sql, $zip, $sql . '.log', $sql . '.ajuste'] as $ruta) {
            if (is_file($ruta)) {
                unlink($ruta);
            }
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }
}
