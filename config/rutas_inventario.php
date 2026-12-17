<?php
declare(strict_types=1);

// Claves de tienda verificadas en InventarioUnificado.sql. No son IDs de ubicación.
// Una ruta permitida además requiere relación activa y acceso a ambas tiendas.
const RUTAS_INVENTARIO = [1 => [2, 3], 2 => [1, 3], 3 => []];

function permiteRutaInventario(int $origen, int $destino): bool
{
    return in_array($destino, RUTAS_INVENTARIO[$origen] ?? [], true);
}

/** Solo se entregan destinos ya visibles para la sesión. La API de guardado vuelve a validarlos. */
function destinosInventario(PDO $pdo, array $ubicaciones): array
{
    if (!usuarioTieneRol([1, 2, 3])) {
        return [];
    }
    $destinos = [];
    $tiendas = [];
    foreach ($ubicaciones as $u) {
        if ($u['tipo'] === 'TIENDA' && $u['id_maquina'] === null) {
            $tiendas[(int)$u['id_tienda']] = (int)$u['id_ubicacion'];
        }
    }
    $relaciones = $pdo->query('SELECT id_tienda_origen, id_tienda_destino FROM public.relacion_abastecimiento
        WHERE estado AND id_tienda_destino IS NOT NULL ORDER BY id_tienda_destino');
    foreach ($relaciones as $r) {
        $de = (int)$r['id_tienda_origen'];
        $a = (int)$r['id_tienda_destino'];
        if (isset($tiendas[$de], $tiendas[$a]) && permiteRutaInventario($de, $a)) {
            $destinos[$tiendas[$de]][] = $tiendas[$a];
        }
    }
    return $destinos;
}
