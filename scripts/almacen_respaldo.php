<?php
declare(strict_types=1);

const VMM_BUCKET = 'respaldos-vmm';

function vmmReferenciaValida(string $referencia): bool
{
    return preg_match('~^respaldos-vmm/[0-9]{14}-[a-f0-9]{64}\.zip$~D', $referencia) === 1;
}

function vmmNombreDescarga(string $referencia): string
{
    $fecha = substr($referencia, strlen(VMM_BUCKET) + 1, 14);
    return 'VendingMiniMarket-' . substr($fecha, 0, 8) . '-' . substr($fecha, 8) . '.zip';
}

// Cada petición usa solo un endpoint fijo y una referencia generada por el servidor.
// La clave de Storage se queda en el servidor. Se rechazan redirecciones y buckets públicos.
function vmmStorage(string $operacion, string $referencia = '', $archivo = null): void
{
    $proyecto = (string)getenv('VMM_SUPABASE_REF');
    $clave = (string)getenv('VMM_STORAGE_KEY');
    if (!preg_match('/^[a-z0-9]{20}$/D', $proyecto) || !str_starts_with($clave, 'sb_secret_')
        || preg_match('/\s/', $clave) || !function_exists('curl_init')) {
        throw new RuntimeException('Falta configurar el almacenamiento privado.');
    }
    if ($operacion !== 'bucket' && (!vmmReferenciaValida($referencia) || !is_resource($archivo))) {
        throw new RuntimeException('La referencia del respaldo no es válida.');
    }

    $ruta = match ($operacion) {
        'bucket' => 'bucket/' . VMM_BUCKET,
        'subir' => 'object/' . $referencia,
        'descargar' => 'object/authenticated/' . $referencia,
    };
    $curl = curl_init("https://{$proyecto}.supabase.co/storage/v1/{$ruta}");
    $headers = ['apikey: ' . $clave];
    curl_setopt_array($curl, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FAILONERROR => true,
    ]);
    if ($operacion === 'subir') {
        rewind($archivo);
        $headers[] = 'Content-Type: application/zip';
        $headers[] = 'x-upsert: false';
        curl_setopt_array($curl, [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $archivo,
            CURLOPT_INFILESIZE => fstat($archivo)['size'],
            CURLOPT_CUSTOMREQUEST => 'POST',
        ]);
    } elseif ($operacion === 'descargar') {
        curl_setopt($curl, CURLOPT_FILE, $archivo);
    }
    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
    $respuesta = curl_exec($curl);
    $codigo = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($respuesta === false || $codigo < 200 || $codigo >= 300) {
        throw new RuntimeException("Storage rechazó la operación {$operacion} (HTTP {$codigo}).");
    }
    if ($operacion === 'bucket') {
        $bucket = json_decode((string)$respuesta, true);
        if (($bucket['public'] ?? null) !== false || ($bucket['id'] ?? null) !== VMM_BUCKET) {
            throw new RuntimeException('Se requiere un bucket privado para los respaldos.');
        }
    }
}

// Se valida la descarga completa antes de enviar bytes al navegador o registrar un éxito.
function vmmDescargaVerificada(string $referencia)
{
    $archivo = tmpfile();
    if (!$archivo) {
        throw new RuntimeException('Sin espacio temporal para verificar la copia.');
    }
    vmmStorage('descargar', $referencia, $archivo);
    rewind($archivo);
    $hash = hash_init('sha256');
    $bytes = hash_update_stream($hash, $archivo);
    if ($bytes === 0 || !hash_equals(substr($referencia, -68, 64), hash_final($hash))) {
        throw new RuntimeException('La descarga no coincide con el archivo original.');
    }
    rewind($archivo);
    return $archivo;
}
