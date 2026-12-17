-- Diagnóstico de solo lectura. Sirve antes y después de la consolidación.
-- Ejecutar con permisos de consulta sobre el esquema public.
BEGIN TRANSACTION READ ONLY;

-- 1. Conteo por tienda. Un mismo producto en dos ubicaciones cuenta una sola vez.
WITH saldos AS (
    SELECT t.id_tienda, t.nombre, e.id_producto, sum(e.cantidad) AS cantidad,
           min(e.stock_minimo) AS minimo_menor, max(e.stock_minimo) AS minimo_mayor
    FROM public.tienda t
    LEFT JOIN public.ubicacion_inventario u ON u.id_tienda=t.id_tienda AND u.estado
    LEFT JOIN public.existencia e USING (id_ubicacion)
    WHERE t.estado
    GROUP BY t.id_tienda, t.nombre, e.id_producto
)
SELECT id_tienda, nombre, count(id_producto) AS productos,
       coalesce(sum(cantidad),0) AS unidades_netas,
       count(*) FILTER (WHERE cantidad<0) AS negativos,
       count(*) FILTER (WHERE cantidad=0) AS agotados,
       count(*) FILTER (WHERE minimo_menor<>minimo_mayor) AS minimos_distintos
FROM saldos GROUP BY id_tienda,nombre ORDER BY id_tienda;

-- 2. Saldos negativos y unidades necesarias para llegar a cero.
SELECT t.nombre AS tienda, p.id_producto, p.nombre AS producto, sum(e.cantidad) AS saldo,
       -sum(e.cantidad) AS faltante_para_cero, max(e.stock_minimo) AS minimo
FROM public.existencia e
JOIN public.ubicacion_inventario u USING (id_ubicacion)
JOIN public.tienda t USING (id_tienda)
JOIN public.producto p USING (id_producto)
WHERE t.estado AND u.estado
GROUP BY t.id_tienda,t.nombre,p.id_producto,p.nombre HAVING sum(e.cantidad)<0
ORDER BY saldo,tienda,producto;

-- 3. Códigos faltantes. Se requiere comparar con la fuente del catálogo.
SELECT count(*) OVER () AS total_sin_codigos, id_producto, nombre
FROM public.producto
WHERE estado AND nullif(trim(codigo_articulo_retail),'') IS NULL
  AND nullif(trim(codigo_barras),'') IS NULL
ORDER BY nombre,id_producto;

-- 4. Separar lo recibido de lo reservado en entradas pendientes.
-- No volver a recibir unidades que están esperando confirmación.
WITH entradas AS (
    SELECT m.id_pedido, d.id_producto,
           coalesce(sum(d.cantidad) FILTER (WHERE m.estado='CONFIRMADO'),0) AS confirmadas,
           coalesce(sum(d.cantidad) FILTER (WHERE m.estado='PENDIENTE'),0) AS reservadas,
           array_agg(DISTINCT m.id_movimiento) FILTER (WHERE m.estado='PENDIENTE') AS pendientes
    FROM public.movimiento_inventario m
    JOIN public.detalle_movimiento d USING (id_movimiento)
    WHERE m.tipo_movimiento='ENTRADA' AND m.id_pedido IS NOT NULL
    GROUP BY m.id_pedido,d.id_producto
)
SELECT pd.id_pedido, pd.id_producto,p.nombre,pd.cantidad_solicitada,pd.cantidad_recibida,
       coalesce(e.confirmadas,0) AS entradas_confirmadas, coalesce(e.reservadas,0) AS en_revision,
       e.pendientes AS movimientos_pendientes,
       pd.cantidad_solicitada-pd.cantidad_recibida-coalesce(e.reservadas,0) AS sin_reservar
FROM public.pedido_detalle pd
JOIN public.producto p USING (id_producto)
LEFT JOIN entradas e USING (id_pedido,id_producto)
WHERE pd.id_pedido IN (13,16) OR e.reservadas>0 OR pd.cantidad_recibida<>coalesce(e.confirmadas,0)
ORDER BY pd.id_pedido,pd.id_producto;

-- 5. Orígenes y destinos de abastecimiento directo entre tiendas.
SELECT o.nombre AS origen,d.nombre AS destino
FROM public.relacion_abastecimiento r
JOIN public.tienda o ON o.id_tienda=r.id_tienda_origen AND o.estado
JOIN public.tienda d ON d.id_tienda=r.id_tienda_destino AND d.estado
WHERE r.estado ORDER BY o.nombre,d.nombre;
COMMIT;
