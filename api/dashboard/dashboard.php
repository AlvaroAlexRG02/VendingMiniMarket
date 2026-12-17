<?php

/**
 * API del dashboard — VendingMiniMarket
 *
 * HU-48  Dashboard principal segun rol.
 *   Administrador / Gerente General -> vista consolidada de todas las ubicaciones
 *                                      (pueden filtrar por tienda), con utilidad estimada.
 *   Encargado / Dependiente         -> solo la informacion de su ubicacion autorizada.
 *
 * Idea de diseño: el dashboard muestra primero lo urgente, en el bloque
 * "Requiere atención" (campo `urgente` de la respuesta):
 *   - Existencias negativas (todos los roles, en sus tiendas).
 *   - Último respaldo fallido (solo Administrador / Gerente General).
 *   - Ventas sin costo registrado en los últimos 7 días (solo Administrador / Gerente General).
 *
 * accion=resumen&id_tienda=&fecha=YYYY-MM-DD
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/permisos.php';
require_once __DIR__ . '/../../config/ubicaciones.php';
require_once __DIR__ . '/../../config/reportes_lib.php';

/*
 * Este endpoint solo lee la sesión (nunca la modifica), así que se libera de
 * inmediato el candado del archivo de sesión. Sin esto, PHP mantiene la
 * sesión bloqueada hasta que termina todo el script, y como el dashboard
 * dispara esta consulta en paralelo con la de alertas, ambas terminan
 * esperándose una a la otra en vez de correr al mismo tiempo.
 */
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

function accionResumen(PDO $pdo): void
{
    if (empty($_SESSION['usuario'])) {
        respuesta(false, null, 'Debe iniciar sesión.', 401);
    }

    $tiendas = tiendasPermitidas($pdo);
    $consolidado = esAdministradorOGerente();

    $listaTiendas = [];
    foreach ($tiendas as $id => $nombre) {
        $listaTiendas[] = ['id_tienda' => $id, 'nombre' => $nombre];
    }

    $fecha = trim((string)($_GET['fecha'] ?? ''));
    if (!fechaValida($fecha)) {
        $fecha = hoyCostaRica();
    }

    $idTienda = (int)($_GET['id_tienda'] ?? 0);
    if ($idTienda > 0 && !isset($tiendas[$idTienda])) {
        respuesta(false, null, 'No tiene acceso a la tienda seleccionada.', 403);
    }

    $base = [
        'fecha'               => $fecha,
        'consolidado'         => $consolidado,
        'tiendas'             => $listaTiendas,
        'puede_elegir_tienda' => count($tiendas) > 1,
        'puede_ver_utilidad'  => $consolidado,
    ];

    if (!$tiendas) {
        respuesta(true, $base + [
            'ventas' => ['total' => 0, 'unidades' => 0, 'ventas' => 0],
            'utilidad' => null,
            'por_tienda' => [],
            'tendencia' => [],
            'inventario' => ['criticos' => 0, 'agotados' => 0, 'bajo_minimo' => 0, 'negativos' => 0],
            'alertas' => ['pendientes' => 0, 'activas' => 0],
            'movimientos' => ['total' => 0, 'ultimos' => []],
            'urgente' => [],
        ]);
    }

    $ids = $idTienda > 0 ? [$idTienda] : array_keys($tiendas);
    $lista = listaEnteros($ids);
    $zona = ZONA_REPORTES;

    /*
     * Tendencia de ventas (7 días), inventario crítico, alertas pendientes,
     * total de movimientos y últimos movimientos: todo en UNA sola consulta.
     * Antes eran 3 consultas separadas; como la base vive en Supabase (fuera
     * de la red local), cada ida y vuelta cuesta cientos de ms, así que
     * unirlas en un solo viaje es lo que realmente reduce la espera.
     */
    $inicioTendencia = (new DateTimeImmutable($fecha))->modify('-6 days')->format('Y-m-d');
    $par = new Parametros();
    $lineas = sqlLineasVenta($pdo, ['inicio' => $inicioTendencia, 'fin' => $fecha, 'ids_tiendas' => $ids], $par);

    $ubicaciones = "SELECT id_ubicacion FROM ubicacion_inventario WHERE id_tienda IN ($lista)";

    // PDO pgsql no permite repetir el mismo nombre de parámetro, así que el filtro
    // de fecha/ubicación se arma dos veces con marcadores distintos (mismo valor).
    $fechaMovA = $par->agregar($fecha);
    $filtroMovA = "(m.fecha_movimiento AT TIME ZONE '$zona')::date = CAST($fechaMovA AS DATE)
                   AND (m.id_ubicacion_origen IN ($ubicaciones) OR m.id_ubicacion_destino IN ($ubicaciones))";
    $fechaMovB = $par->agregar($fecha);
    $filtroMovB = "(m.fecha_movimiento AT TIME ZONE '$zona')::date = CAST($fechaMovB AS DATE)
                   AND (m.id_ubicacion_origen IN ($ubicaciones) OR m.id_ubicacion_destino IN ($ubicaciones))";

    /*
     * Último respaldo (no depende de la tienda). Solo lo ven Administrador y
     * Gerente General, que son los roles con acceso al módulo de respaldos.
     */
    $sqlRespaldo = $consolidado
        ? "(SELECT row_to_json(r) FROM (
               SELECT estado, tipo, fecha_inicio, observaciones
               FROM respaldo
               ORDER BY fecha_inicio DESC, id_respaldo DESC
               LIMIT 1
           ) r)"
        : 'NULL';

    $st = $pdo->prepare("
        WITH lineas AS ($lineas),
        agregada AS (
            SELECT fecha, id_tienda, COUNT(DISTINCT fuente || id_venta) AS ventas, SUM(cantidad) AS unidades,
                   SUM(subtotal) AS subtotal, SUM(total) AS total, SUM(costo_total) AS costo,
                   COUNT(*) FILTER (WHERE sin_costo) AS sin_costo
            FROM lineas GROUP BY fecha, id_tienda
        ),
        condiciones_alerta AS (
            -- Reflejar el saldo actual sin depender de que la campana ya haya sincronizado.
            SELECT CASE WHEN a.tipo_alerta IS DISTINCT FROM
                (CASE WHEN e.cantidad < 0 THEN 'negativo' WHEN e.cantidad = 0 THEN 'cero' ELSE 'bajo' END)
                THEN 'PENDIENTE' ELSE a.estado END AS estado
            FROM existencia e
            JOIN ubicacion_inventario u ON u.id_ubicacion=e.id_ubicacion AND u.estado
            JOIN tienda t ON t.id_tienda=u.id_tienda AND t.estado
            JOIN producto p ON p.id_producto=e.id_producto AND p.estado
            LEFT JOIN alerta_inventario a ON a.id_ubicacion=e.id_ubicacion AND a.id_producto=e.id_producto
                AND a.estado <> 'RESUELTA'
            WHERE u.id_tienda IN ($lista) AND (e.cantidad<=0 OR e.cantidad<=COALESCE(e.stock_minimo,0))
        )
        SELECT
            (SELECT COALESCE(json_agg(row_to_json(agregada)), '[]'::json) FROM agregada) AS ventas_json,
            (SELECT COUNT(*) FROM existencia e
               JOIN ubicacion_inventario u ON u.id_ubicacion = e.id_ubicacion AND u.estado = TRUE
               JOIN producto p ON p.id_producto = e.id_producto AND p.estado = TRUE
              WHERE u.id_tienda IN ($lista) AND e.cantidad = 0) AS agotados,
            (SELECT COUNT(*) FROM existencia e
               JOIN ubicacion_inventario u ON u.id_ubicacion = e.id_ubicacion AND u.estado = TRUE
               JOIN producto p ON p.id_producto = e.id_producto AND p.estado = TRUE
              WHERE u.id_tienda IN ($lista) AND e.cantidad > 0 AND e.cantidad <= e.stock_minimo) AS bajo_minimo,
            (SELECT COUNT(*) FROM existencia e
               JOIN ubicacion_inventario u ON u.id_ubicacion = e.id_ubicacion AND u.estado = TRUE
               JOIN producto p ON p.id_producto = e.id_producto AND p.estado = TRUE
              WHERE u.id_tienda IN ($lista) AND e.cantidad < 0) AS negativos,
            (
                SELECT COALESCE(json_agg(neg), '[]'::json) FROM (
                    SELECT p.nombre AS producto, t.nombre AS tienda, u.nombre AS ubicacion, e.cantidad
                    FROM existencia e
                    JOIN ubicacion_inventario u ON u.id_ubicacion = e.id_ubicacion AND u.estado = TRUE
                    JOIN tienda t ON t.id_tienda = u.id_tienda
                    JOIN producto p ON p.id_producto = e.id_producto AND p.estado = TRUE
                    WHERE u.id_tienda IN ($lista) AND e.cantidad < 0
                    ORDER BY e.cantidad ASC, p.nombre
                    LIMIT 3
                ) neg
            ) AS negativos_json,
            $sqlRespaldo AS respaldo_json,
            (SELECT COUNT(*) FROM condiciones_alerta WHERE estado IN ('PENDIENTE', 'ATENDIDA')) AS activas,
            (SELECT COUNT(*) FROM condiciones_alerta WHERE estado = 'PENDIENTE') AS alertas,
            (SELECT COUNT(*) FROM movimiento_inventario m WHERE $filtroMovA) AS movimientos,
            (
                SELECT COALESCE(json_agg(fila), '[]'::json) FROM (
                    SELECT m.fecha_movimiento AS fecha, m.tipo_movimiento AS tipo, m.estado, m.motivo, m.id_pedido,
                           TRIM(u.nombre || ' ' || COALESCE(u.apellido, '')) AS usuario,
                           (SELECT COUNT(*) FROM detalle_movimiento d WHERE d.id_movimiento = m.id_movimiento) AS lineas,
                           (SELECT STRING_AGG(p.nombre || ': ' || x.cantidad || ' u.', ', ' ORDER BY p.nombre)
                              FROM (SELECT id_producto, cantidad FROM detalle_movimiento WHERE id_movimiento = m.id_movimiento LIMIT 2) x
                              JOIN producto p ON p.id_producto = x.id_producto) AS detalle
                    FROM movimiento_inventario m
                    JOIN usuario u ON u.id_usuario = m.id_usuario
                    WHERE $filtroMovB
                    ORDER BY m.fecha_movimiento DESC
                    LIMIT 8
                ) fila
            ) AS ultimos_json
    ");
    $st->execute($par->valores);
    $fila = $st->fetch();

    $ventas = ['total' => 0.0, 'subtotal' => 0.0, 'unidades' => 0.0, 'ventas' => 0.0, 'costo' => 0.0];
    $ventasPorTienda = [];
    $ingresosPorDia = [];
    $lineasSinCosto = 0;

    foreach (numerico(json_decode($fila['ventas_json'], true) ?: [], ['ventas', 'unidades', 'subtotal', 'total', 'costo', 'sin_costo']) as $filaVenta) {
        $dia = substr((string)$filaVenta['fecha'], 0, 10);
        $ingresosPorDia[$dia] = ($ingresosPorDia[$dia] ?? 0.0) + $filaVenta['subtotal'];
        $lineasSinCosto += (int)$filaVenta['sin_costo'];

        if ($dia !== $fecha) {
            continue;
        }

        $ventasPorTienda[(int)$filaVenta['id_tienda']] = $filaVenta;
        foreach ($ventas as $clave => $_) {
            $ventas[$clave] += $filaVenta[$clave];
        }
    }

    $porTienda = [];
    foreach ($ids as $id) {
        $filaVenta = $ventasPorTienda[$id] ?? ['total' => 0.0, 'unidades' => 0.0, 'ventas' => 0.0];
        $porTienda[] = ['tienda' => $tiendas[$id], 'total' => $filaVenta['total'], 'unidades' => $filaVenta['unidades'], 'ventas' => $filaVenta['ventas']];
    }
    usort($porTienda, fn ($a, $b) => $b['total'] <=> $a['total']);

    $tendencia = [];
    for ($i = 6; $i >= 0; $i--) {
        $dia = (new DateTimeImmutable($fecha))->modify("-$i days")->format('Y-m-d');
        $tendencia[] = ['fecha' => $dia, 'ingresos' => $ingresosPorDia[$dia] ?? 0.0];
    }

    $utilidad = null;
    if ($consolidado) {
        $valor = $ventas['subtotal'] - $ventas['costo'];
        $utilidad = [
            'valor'  => round($valor, 2),
            'margen' => $ventas['subtotal'] > 0 ? round($valor / $ventas['subtotal'] * 100, 1) : 0.0,
        ];
    }

    $conteos = numerico([$fila], ['agotados', 'bajo_minimo', 'negativos', 'alertas', 'activas', 'movimientos'])[0];

    $inv = [
        'agotados'    => $conteos['agotados'],
        'bajo_minimo' => $conteos['bajo_minimo'],
        'negativos'   => $conteos['negativos'],
        'criticos'    => $conteos['agotados'] + $conteos['bajo_minimo'] + $conteos['negativos'],
    ];
    $alertasPendientes = (int)$conteos['alertas'];
    $totalMov = (int)$conteos['movimientos'];

    $ultimos = array_map(function (array $m): array {
        $detalle = $m['detalle'] ?? '';
        if ((int)$m['lineas'] > 2) {
            $detalle .= ' y ' . ((int)$m['lineas'] - 2) . ' más';
        }

        return [
            'fecha'       => $m['fecha'],
            'tipo'        => $m['tipo'],
            'estado'      => $m['estado'],
            'descripcion' => $detalle !== '' ? $detalle : ($m['motivo'] ?? '-'),
            'referencia'  => $m['id_pedido'] ? 'PED-' . str_pad((string)$m['id_pedido'], 6, '0', STR_PAD_LEFT) : ($m['motivo'] ?? '-'),
            'usuario'     => $m['usuario'],
        ];
    }, json_decode($fila['ultimos_json'], true) ?: []);

    $urgente = construirUrgente(
        $inv['negativos'],
        json_decode((string)$fila['negativos_json'], true) ?: [],
        $consolidado ? json_decode((string)($fila['respaldo_json'] ?? ''), true) : null,
        $consolidado ? $lineasSinCosto : 0,
        $consolidado,
        $inicioTendencia,
        $fecha
    );

    respuesta(true, $base + [
        'urgente'     => $urgente,
        'ventas'      => $ventas,
        'utilidad'    => $utilidad,
        'por_tienda'  => $porTienda,
        'tendencia'   => $tendencia,
        'inventario'  => $inv,
        'alertas'     => ['pendientes' => $alertasPendientes, 'activas' => (int)$conteos['activas']],
        'movimientos' => ['total' => $totalMov, 'ultimos' => $ultimos],
    ]);
}

/**
 * Arma la lista de asuntos urgentes, de mayor a menor gravedad. Cada asunto
 * trae lo necesario para dibujarlo: nivel (rojo / naranja), título, detalle
 * y a dónde ir para resolverlo.
 */
function construirUrgente(int $negativos, array $ejemplosNegativos, ?array $respaldo, int $sinCosto, bool $consolidado, string $desde, string $hasta): array
{
    $urgente = [];
    $puedeVerReportes = usuarioTieneRol([1, 2, 3]);

    if ($negativos > 0) {
        $ejemplos = array_map(
            // Si el nombre de la ubicación ya incluye la tienda, no se repite.
            fn ($e) => "{$e['producto']} (" .
                (stripos((string)$e['ubicacion'], (string)$e['tienda']) !== false ? $e['ubicacion'] : "{$e['tienda']} · {$e['ubicacion']}") .
                "): {$e['cantidad']}",
            $ejemplosNegativos
        );
        $resto = $negativos - count($ejemplos);

        $urgente[] = [
            'clave'   => 'negativos',
            'nivel'   => 'rojo',
            'icono'   => 'fa-solid fa-arrow-trend-down',
            'titulo'  => $negativos === 1 ? '1 existencia en negativo' : "$negativos existencias en negativo",
            'detalle' => implode(' · ', $ejemplos) . ($resto > 0 ? " y $resto más" : '') .
                         '. Hay salidas registradas sin stock: revise entradas o ajustes pendientes.',
            'enlace'  => $puedeVerReportes
                ? '../reportes/reportes.php?reporte=inventario&estado=NEGATIVO'
                : '../inventario/inventario.php',
            'accion'  => 'Revisar existencias',
        ];
    }

    if ($consolidado && $respaldo && ($respaldo['estado'] ?? '') === 'FALLIDO') {
        $tipo = ($respaldo['tipo'] ?? '') === 'AUTOMATICO' ? 'automático' : 'manual';

        $urgente[] = [
            'clave'   => 'respaldo',
            'nivel'   => 'rojo',
            'icono'   => 'fa-solid fa-database',
            'titulo'  => 'El último respaldo falló',
            'detalle' => "Respaldo $tipo del " . fechaHoraCostaRica($respaldo['fecha_inicio'] ?? null) .
                         '. La información no está protegida hasta que se genere un respaldo exitoso.',
            'enlace'  => '../respaldo/respaldo.php',
            'accion'  => 'Ir a respaldos',
        ];
    }

    if ($consolidado && $sinCosto > 0) {
        $urgente[] = [
            'clave'   => 'sin_costo',
            'nivel'   => 'naranja',
            'icono'   => 'fa-solid fa-tag',
            'titulo'  => $sinCosto === 1 ? '1 línea vendida sin costo' : "$sinCosto líneas vendidas sin costo",
            'detalle' => 'Entre el ' . date('d/m', strtotime($desde)) . ' y el ' . date('d/m', strtotime($hasta)) .
                         ' se vendieron productos sin costo registrado: la utilidad sale sobrevalorada. Registre el costo en Precios por tienda.',
            'enlace'  => '../reportes/reportes.php?reporte=utilidad',
            'accion'  => 'Ver utilidad',
        ];
    }

    return $urgente;
}

$accion = (string)($_GET['accion'] ?? 'resumen');

try {
    if ($accion !== 'resumen') {
        respuesta(false, null, 'Acción no reconocida.', 404);
    }

    accionResumen($pdo);
} catch (Throwable $e) {
    error_log('[dashboard] ' . $e->getMessage());
    respuesta(false, null, 'Ocurrió un error interno. Intente nuevamente.', 500);
}
