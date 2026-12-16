<?php
declare(strict_types=1);
require_once __DIR__ . '/generar_respaldo.php';

// El botón y el cron comparten la misma transacción para el historial y la auditoría.
function vmmRegistrarResultado(PDO $pdo, string $inicio, ?int $usuario, ?string $ip, array $resultado): int
{
    $tipo = $usuario === null ? 'AUTOMATICO' : 'MANUAL';
    $estado = $resultado['success'] ? 'EXITOSO' : 'FALLIDO';
    $detalle = $resultado['success']
        ? 'ZIP cifrado y verificado. Tamaño de la copia en bytes: ' . $resultado['tamano']
        : $resultado['error'];
    $pdo->beginTransaction();
    try {
        $pdo->exec("SET LOCAL TIME ZONE 'America/Costa_Rica'");
        $consulta = $pdo->prepare("
            INSERT INTO public.respaldo (id_usuario, tipo, fecha_inicio, fecha_fin,
                estado, cobertura, referencia, observaciones)
            VALUES (:usuario, :tipo, :inicio, NOW(), :estado, 'Esquema public y datos de la aplicación',
                :referencia, :detalle)
            RETURNING id_respaldo
        ");
        $consulta->execute([
            'usuario' => $usuario, 'tipo' => $tipo, 'inicio' => $inicio, 'estado' => $estado,
            'referencia' => $resultado['success'] ? $resultado['ruta'] : null,
            'detalle' => $detalle,
        ]);
        $id = (int)$consulta->fetchColumn();
        $auditoria = $pdo->prepare("
            INSERT INTO public.bitacora_auditoria (id_usuario, id_tienda, entidad, accion,
                valor_anterior, valor_nuevo, resultado, ip_origen, fecha)
            VALUES (:usuario, NULL, 'RESPALDO', 'GENERACION_RESPALDO', NULL,
                CAST(:datos AS JSONB), :estado, :ip, NOW())
        ");
        $auditoria->execute([
            'usuario' => $usuario, 'ip' => $ip, 'estado' => $estado,
            'datos' => json_encode([
                'id_respaldo' => $id, 'tipo' => $tipo, 'estado' => $estado,
                'archivo' => $resultado['archivo'] ?? null, 'tamano' => $resultado['tamano'] ?? null,
                'error' => $resultado['error'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function vmmEjecutarRespaldo(PDO $pdo, array $conexion, ?int $usuario = null, ?string $ip = null): array
{
    $inicio = (new DateTimeImmutable('now', new DateTimeZone('America/Costa_Rica')))->format('Y-m-d H:i:sP');
    $lock = $pdo->query('SELECT CASE WHEN pg_try_advisory_lock(731547, 2) THEN 1 ELSE 0 END');
    $adquirido = (int)$lock->fetchColumn() === 1;
    $lock->closeCursor();
    if (!$adquirido) {
        return ['success' => false, 'error' => 'Ya se está generando otro respaldo.', 'ocupado' => true];
    }
    try {
        $resultado = vmmGenerarRespaldo($conexion);
        $resultado['id_respaldo'] = vmmRegistrarResultado($pdo, $inicio, $usuario, $ip, $resultado);
        return $resultado;
    } finally {
        $pdo->query('SELECT pg_advisory_unlock(731547, 2)');
    }
}
