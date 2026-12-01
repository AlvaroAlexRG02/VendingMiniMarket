<?php

/**
 * API de recepción de pedidos — VendingMiniMarket
 *
 * HU-32  Recepción de pedidos (parcial o total)
 *
 * No crea tablas nuevas de "recepción": reutiliza la
 * infraestructura de inventario que ya existía sin usarse
 * (movimiento_inventario, detalle_movimiento, existencia).
 *
 *   registrar_recepcion  -> crea movimiento_inventario (tipo ENTRADA)
 *                           + detalle_movimiento, y la confirma de una
 *                           vez: actualiza existencia,
 *                           pedido_detalle.cantidad_recibida y
 *                           recalcula pedido.estado. Quien reciba la
 *                           mercadería (cualquier rol habilitado) la
 *                           confirma al registrarla; no hay un paso
 *                           manual aparte de validación.
 *   listar_recepciones_pedido -> historial de recepciones de
 *                           un pedido puntual.
 *
 * Usa PDO ($pdo), igual que api/compras/pedidos.php.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/permisos.php';
require_once __DIR__ . '/../../config/cierre.php';
require_once __DIR__ . '/../../config/ubicaciones.php';

const ESTADOS_PEDIDO_FINALES_RECEPCION = ['RECIBIDO', 'CANCELADO'];


/* ==========================================================
   UTILIDADES GENERALES (mismo patrón que api/compras/pedidos.php)
========================================================== */

function db(): PDO
{
    global $pdo;
    return $pdo;
}

function respuesta(bool $success, $data = null, string $message = '', int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    echo json_encode(
        ['success' => $success, 'data' => $data, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function exigirSesion(): array
{
    if (empty($_SESSION['usuario'])) {
        respuesta(false, null, 'Debe iniciar sesión.', 401);
    }

    return $_SESSION['usuario'];
}

/** HU-32: Dependiente, Encargado, Gerente General o Administrador pueden registrar una recepción. */
function exigirPuedeRegistrarRecepcion(): array
{
    $usuario = exigirSesion();

    if (!esAdministrador() && !esGerenteGeneral() && !esEncargado() && !esDependiente()) {
        respuesta(false, null, 'No tiene permisos para registrar recepciones.', 403);
    }

    return $usuario;
}

function exigirPost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        respuesta(false, null, 'Método no permitido.', 405);
    }
}

function leerEntrada(): array
{
    $crudo = file_get_contents('php://input');
    $datos = json_decode($crudo === false ? '' : $crudo, true);

    return is_array($datos) ? $datos : $_POST;
}

function manejarErrorBD(PDOException $e, string $mensajeGeneral): void
{
    $codigo = (string)$e->getCode();

    if ($codigo === '23503') {
        respuesta(false, null, 'La operación se relaciona con un registro que no existe.', 409);
    }

    if ($mensajeCierre = mensajeDiaCerrado($e)) {
        respuesta(false, null, $mensajeCierre, 423);
    }
    error_log('[recepciones] ' . $e->getMessage());
    respuesta(false, null, $mensajeGeneral, 500);
}

function enTransaccion(callable $accion, string $mensajeError)
{
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $resultado = $accion();
        $pdo->commit();
        return $resultado;
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respuesta(false, null, $e->getMessage(), 409);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) {
            manejarErrorBD($e, $mensajeError);
        }
        error_log('[recepciones] ' . $e->getMessage());
        respuesta(false, null, $mensajeError, 500);
    }
}

function auditar(string $entidad, string $accion, ?array $antes, ?array $despues): void
{
    $st = db()->prepare("
        INSERT INTO bitacora_auditoria
            (id_usuario, entidad, accion, valor_anterior, valor_nuevo, resultado, ip_origen, fecha)
        VALUES
            (:id_usuario, :entidad, :accion, CAST(:anterior AS jsonb), CAST(:nuevo AS jsonb), 'EXITOSO', :ip, NOW())
    ");

    $st->execute([
        ':id_usuario' => (int)($_SESSION['usuario']['id_usuario'] ?? 0) ?: null,
        ':entidad'    => $entidad,
        ':accion'     => $accion,
        ':anterior'   => $antes !== null ? json_encode($antes, JSON_UNESCAPED_UNICODE) : null,
        ':nuevo'      => $despues !== null ? json_encode($despues, JSON_UNESCAPED_UNICODE) : null,
        ':ip'         => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
}


/* ==========================================================
   HELPERS DE PEDIDO
========================================================== */

/** Pedido + su ubicación/tienda, o responde 404 si no existe. */
function obtenerPedidoParaRecepcion(int $idPedido, bool $bloquear = false): array
{
    $bloqueo = $bloquear ? ' FOR UPDATE OF ped' : '';
    $st = db()->prepare(
        "
        SELECT ped.id_pedido, ped.estado, ped.requiere_aprobacion,
               ped.id_ubicacion, ubi.id_tienda
        FROM pedido ped
        JOIN ubicacion_inventario ubi ON ubi.id_ubicacion = ped.id_ubicacion
        WHERE ped.id_pedido = :id" . $bloqueo
    );
    $st->execute([':id' => $idPedido]);
    $pedido = $st->fetch();

    if (!$pedido) {
        respuesta(false, null, 'El pedido no existe.', 404);
    }

    return $pedido;
}

/** Postgres puede devolver booleanos como bool o como 't' / 'f'. */
function pedidoRequiereAprobacion(array $pedido): bool
{
    return in_array($pedido['requiere_aprobacion'], [true, 1, '1', 't', 'true'], true);
}

/** Cantidades solicitadas/recibidas por producto de un pedido, indexadas por id_producto. */
function pedidoDetallePendiente(int $idPedido): array
{
    $st = db()->prepare("
        SELECT id_producto, cantidad_solicitada, cantidad_recibida
        FROM pedido_detalle
        WHERE id_pedido = :id
    ");
    $st->execute([':id' => $idPedido]);

    $detalle = [];
    foreach ($st->fetchAll() as $fila) {
        $detalle[(int)$fila['id_producto']] = [
            'cantidad_solicitada'          => (int)$fila['cantidad_solicitada'],
            'cantidad_recibida'            => (int)$fila['cantidad_recibida'],
            'cantidad_reservada_pendiente' => 0,
        ];
    }

    // Cantidades ya reclamadas por recepciones registradas pero todavía sin
    // confirmar (movimiento_inventario en estado PENDIENTE). Deben restarse
    // también: de lo contrario, si existen varias recepciones pendientes de
    // confirmar al mismo tiempo para el mismo pedido, se podría recibir más
    // de lo solicitado en cuanto un Encargado/Administrador las confirme todas.
    $reservado = db()->prepare("
        SELECT dm.id_producto, SUM(dm.cantidad) AS total
        FROM detalle_movimiento dm
        JOIN movimiento_inventario m ON m.id_movimiento = dm.id_movimiento
        WHERE m.id_pedido = :id AND m.tipo_movimiento = 'ENTRADA' AND m.estado = 'PENDIENTE'
        GROUP BY dm.id_producto
    ");
    $reservado->execute([':id' => $idPedido]);

    foreach ($reservado->fetchAll() as $fila) {
        $idProducto = (int)$fila['id_producto'];
        if (isset($detalle[$idProducto])) {
            $detalle[$idProducto]['cantidad_reservada_pendiente'] = (int)$fila['total'];
        }
    }

    return $detalle;
}

function leerItemsRecepcion(array $in, array $detallePendiente, array $reservadas = []): array
{
    $items = $in['items'] ?? [];

    if (!is_array($items) || !$items) {
        throw new DomainException('Debe indicar al menos un producto recibido.');
    }

    $limpios = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new DomainException('El detalle de la recepción no es válido.');
        }
        $idProducto = filter_var($item['id_producto'] ?? null, FILTER_VALIDATE_INT);
        $cantidad = filter_var($item['cantidad'] ?? null, FILTER_VALIDATE_INT);

        if ($idProducto === false || $cantidad === false || $idProducto <= 0 || $cantidad <= 0) {
            throw new DomainException('Hay productos con datos inválidos en la recepción.');
        }

        if (!isset($detallePendiente[$idProducto])) {
            throw new DomainException('Uno de los productos no pertenece a este pedido.');
        }

        if (isset($limpios[$idProducto])) {
            throw new DomainException('No repita el mismo producto dentro de una recepción.');
        }

        $pendiente = $detallePendiente[$idProducto]['cantidad_solicitada']
            - $detallePendiente[$idProducto]['cantidad_recibida']
            - ($reservadas[$idProducto] ?? 0);

        if ($cantidad > $pendiente) {
            throw new DomainException("La cantidad recibida no puede superar lo pendiente ($pendiente).");
        }

        $limpios[$idProducto] = $cantidad;
    }

    return $limpios;
}


/* ==========================================================
   HU-32 — REGISTRAR RECEPCIÓN
========================================================== */

function accionRegistrarRecepcion(array $in): void
{
    $usuario = exigirPuedeRegistrarRecepcion();
    exigirPost();

    $idPedido = (int)($in['id_pedido'] ?? 0);
    $observaciones = trim((string)($in['observaciones'] ?? ''));

    if ($idPedido <= 0) respuesta(false, null, 'Pedido inválido.', 400);
    if (mb_strlen($observaciones, 'UTF-8') > 500) {
        respuesta(false, null, 'Las observaciones no pueden exceder 500 caracteres.', 400);
    }

    $pedido = obtenerPedidoParaRecepcion($idPedido);
    exigirOperarEnUbicacion(db(), (int)$pedido['id_tienda']);

    $resultado = enTransaccion(function () use (
        $in,
        $idPedido,
        $usuario,
        $observaciones
    ) {
        $pdo = db();

        // Bloqueo por pedido: impide dos recepciones simultáneas que
        // confirmen las mismas unidades.
        $pedido = obtenerPedidoParaRecepcion($idPedido, true);
        if (in_array($pedido['estado'], ESTADOS_PEDIDO_FINALES_RECEPCION, true)) {
            throw new DomainException('Este pedido ya está cerrado y no admite más recepciones.');
        }
        if (pedidoRequiereAprobacion($pedido)) {
            throw new DomainException('El pedido todavía requiere aprobación.');
        }
        if (!in_array($pedido['estado'], ['PENDIENTE', 'EN_CAMINO', 'PARCIAL'], true)) {
            throw new DomainException('El estado del pedido no permite recibir mercadería.');
        }

        $detallePendiente = pedidoDetallePendiente($idPedido);
        $items = leerItemsRecepcion($in, $detallePendiente);

        // Quien recibe la mercadería la confirma al registrarla: el pedido ya
        // fue aprobado y no existe un paso manual aparte de validación.
        $st = $pdo->prepare("
            INSERT INTO movimiento_inventario
                (id_usuario, id_ubicacion_destino, id_pedido, tipo_movimiento,
                 motivo, observaciones, estado, id_usuario_autoriza,
                 fecha_confirmacion, fecha_autorizacion)
            VALUES
                (:id_usuario, :id_ubicacion, :id_pedido, 'ENTRADA',
                 'Recepción de pedido', :observaciones, 'CONFIRMADO', :id_usuario_autoriza,
                 NOW(), NOW())
            RETURNING id_movimiento
        ");
        $st->execute([
            ':id_usuario'          => $usuario['id_usuario'],
            ':id_ubicacion'        => $pedido['id_ubicacion'],
            ':id_pedido'           => $idPedido,
            ':observaciones'       => $observaciones !== '' ? $observaciones : null,
            ':id_usuario_autoriza' => $usuario['id_usuario'],
        ]);
        $idMovimiento = (int)$st->fetchColumn();

        $detalle = $pdo->prepare("
            INSERT INTO detalle_movimiento (id_movimiento, id_producto, cantidad)
            VALUES (:id_movimiento, :id_producto, :cantidad)
        ");
        foreach ($items as $idProducto => $cantidad) {
            $detalle->execute([
                ':id_movimiento' => $idMovimiento,
                ':id_producto' => $idProducto,
                ':cantidad' => $cantidad,
            ]);
        }

        aplicarRecepcion($idMovimiento, (int)$usuario['id_usuario']);
        auditar('PEDIDO', 'REGISTRAR_RECEPCION', null, [
            'id_pedido' => $idPedido,
            'id_movimiento' => $idMovimiento,
            'items' => $items,
        ]);
        return ['id_movimiento' => $idMovimiento];
    }, 'No se pudo registrar la recepción.');

    respuesta(true, $resultado, 'Recepción registrada y confirmada correctamente.', 201);
}


/* ==========================================================
   HU-32 — CONFIRMAR RECEPCIÓN
========================================================== */

/**
 * Aplica los efectos de una recepción ya registrada: suma a existencia,
 * actualiza pedido_detalle.cantidad_recibida y recalcula pedido.estado.
 * Debe llamarse dentro de una transacción. No valida permisos ni estado
 * del movimiento: eso lo hace quien la invoca.
 */
function aplicarRecepcion(int $idMovimiento, int $idUsuarioAutoriza): void
{
    $pdo = db();

    $movimiento = $pdo->prepare("
        SELECT id_pedido, id_ubicacion_destino
        FROM movimiento_inventario
        WHERE id_movimiento = :id
    ");
    $movimiento->execute([':id' => $idMovimiento]);
    $movimiento = $movimiento->fetch();

    $idPedido    = (int)$movimiento['id_pedido'];
    $idUbicacion = (int)$movimiento['id_ubicacion_destino'];

    $detalle = $pdo->prepare("
        SELECT id_detalle_movimiento, id_producto, cantidad
        FROM detalle_movimiento
        WHERE id_movimiento = :id
    ");
    $detalle->execute([':id' => $idMovimiento]);

    foreach ($detalle->fetchAll() as $fila) {
        $idProducto = (int)$fila['id_producto'];
        $cantidad   = (int)$fila['cantidad'];

        $existencia = $pdo->prepare("
            SELECT id_existencia, cantidad
            FROM existencia
            WHERE id_ubicacion = :ubicacion AND id_producto = :producto
            FOR UPDATE
        ");
        $existencia->execute([':ubicacion' => $idUbicacion, ':producto' => $idProducto]);
        $existencia = $existencia->fetch();

        $anterior = $existencia ? (int)$existencia['cantidad'] : 0;
        $nuevo    = $anterior + $cantidad;

        if ($existencia) {
            $pdo->prepare("UPDATE existencia SET cantidad = :cantidad, fecha_actualizacion = NOW() WHERE id_existencia = :id")
                ->execute([':cantidad' => $nuevo, ':id' => $existencia['id_existencia']]);
        } else {
            $pdo->prepare("
                INSERT INTO existencia (id_ubicacion, id_producto, cantidad, stock_minimo)
                VALUES (:ubicacion, :producto, :cantidad, 0)
            ")->execute([':ubicacion' => $idUbicacion, ':producto' => $idProducto, ':cantidad' => $nuevo]);
        }

        $pdo->prepare("
            UPDATE detalle_movimiento
            SET saldo_destino_anterior = :anterior, saldo_destino_resultante = :nuevo
            WHERE id_detalle_movimiento = :id
        ")->execute([':anterior' => $anterior, ':nuevo' => $nuevo, ':id' => $fila['id_detalle_movimiento']]);

        $pdo->prepare("
            UPDATE pedido_detalle
            SET cantidad_recibida = cantidad_recibida + :cantidad
            WHERE id_pedido = :pedido AND id_producto = :producto
        ")->execute([':cantidad' => $cantidad, ':pedido' => $idPedido, ':producto' => $idProducto]);
    }

    // Recalcular el estado del pedido según lo recibido hasta ahora.
    $totales = $pdo->prepare("
        SELECT
            SUM(cantidad_solicitada) AS total_solicitado,
            SUM(cantidad_recibida) AS total_recibido
        FROM pedido_detalle
        WHERE id_pedido = :id
    ");
    $totales->execute([':id' => $idPedido]);
    $totales = $totales->fetch();

    $nuevoEstado = (int)$totales['total_recibido'] >= (int)$totales['total_solicitado']
        ? 'RECIBIDO'
        : 'PARCIAL';

    $pdo->prepare("
        UPDATE pedido
        SET estado = :estado, id_usuario_actualiza = :usuario, fecha_actualizacion = NOW(),
            requiere_aprobacion = FALSE
        WHERE id_pedido = :id
    ")->execute([':estado' => $nuevoEstado, ':usuario' => $idUsuarioAutoriza, ':id' => $idPedido]);

    $pdo->prepare("
        UPDATE movimiento_inventario
        SET estado = 'CONFIRMADO', fecha_confirmacion = NOW(),
            id_usuario_autoriza = :usuario, fecha_autorizacion = NOW()
        WHERE id_movimiento = :id
    ")->execute([':usuario' => $idUsuarioAutoriza, ':id' => $idMovimiento]);
}


/* ==========================================================
   CONSULTAS
========================================================== */

function accionListarRecepcionesPedido(array $in): void
{
    exigirSesion();

    $idPedido = (int)($_GET['id_pedido'] ?? $in['id_pedido'] ?? 0);

    if ($idPedido <= 0) {
        respuesta(false, null, 'Pedido inválido.', 400);
    }

    $st = db()->prepare("
        SELECT
            m.id_movimiento, m.estado, m.fecha_movimiento, m.fecha_confirmacion,
            m.observaciones,
            u.nombre AS registrado_por_nombre, u.apellido AS registrado_por_apellido,
            ua.nombre AS confirmado_por_nombre, ua.apellido AS confirmado_por_apellido
        FROM movimiento_inventario m
        JOIN usuario u ON u.id_usuario = m.id_usuario
        LEFT JOIN usuario ua ON ua.id_usuario = m.id_usuario_autoriza
        WHERE m.id_pedido = :id AND m.tipo_movimiento = 'ENTRADA'
        ORDER BY m.fecha_movimiento DESC, m.id_movimiento DESC
    ");
    $st->execute([':id' => $idPedido]);
    $movimientos = $st->fetchAll();

    if ($movimientos) {
        $ids = array_column($movimientos, 'id_movimiento');
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $detalle = db()->prepare("
            SELECT dm.id_movimiento, dm.id_producto, p.nombre, dm.cantidad
            FROM detalle_movimiento dm
            JOIN producto p ON p.id_producto = dm.id_producto
            WHERE dm.id_movimiento IN ($marcas)
        ");
        $detalle->execute($ids);

        $detallePorMovimiento = [];
        foreach ($detalle->fetchAll() as $fila) {
            $detallePorMovimiento[(int)$fila['id_movimiento']][] = $fila;
        }

        foreach ($movimientos as &$mov) {
            $mov['detalle'] = $detallePorMovimiento[(int)$mov['id_movimiento']] ?? [];
        }
        unset($mov);
    }

    respuesta(true, $movimientos);
}


/* ==========================================================
   ENRUTADOR
========================================================== */

$entrada = leerEntrada();
$accion  = (string)($_GET['accion'] ?? $entrada['accion'] ?? '');

$acciones = [
    'registrar_recepcion'       => 'accionRegistrarRecepcion',
    'listar_recepciones_pedido' => 'accionListarRecepcionesPedido',
];

try {
    if (!isset($acciones[$accion])) {
        respuesta(false, null, 'Acción no reconocida.', 404);
    }

    $acciones[$accion]($entrada);
} catch (Throwable $e) {
    error_log('[recepciones] ' . $e->getMessage());
    respuesta(false, null, 'Ocurrió un error interno. Intente nuevamente.', 500);
}
