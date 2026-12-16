-- =====================================================================
-- Limpieza única de recomendaciones repetidas (corrección #7)
-- Ejecutar UNA sola vez en el SQL Editor de Supabase, después de subir
-- el cambio de api/recomendaciones/recomendaciones.php.
--
-- Elimina solamente las recomendaciones PENDIENTES (nadie las revisó)
-- de un producto y tienda que ya fue ACEPTADO o DESCARTADO en los
-- últimos 30 días. Las aceptadas, descartadas y revisadas no se tocan.
-- Su historial y alternativas se borran en cascada (ON DELETE CASCADE).
-- =====================================================================

-- 1) Ver primero cuántas se eliminarían:
SELECT COUNT(*) AS pendientes_repetidas
FROM public.recomendacion_producto r
WHERE r.estado = 'PENDIENTE'
  AND EXISTS (
      SELECT 1
      FROM public.recomendacion_producto d
      WHERE d.id_tienda = r.id_tienda
        AND d.id_producto = r.id_producto
        AND d.estado IN ('ACEPTADA', 'DESCARTADA')
        AND d.fecha_actualizacion >= NOW() - INTERVAL '30 days'
  );

-- 2) Eliminarlas:
DELETE FROM public.recomendacion_producto r
WHERE r.estado = 'PENDIENTE'
  AND EXISTS (
      SELECT 1
      FROM public.recomendacion_producto d
      WHERE d.id_tienda = r.id_tienda
        AND d.id_producto = r.id_producto
        AND d.estado IN ('ACEPTADA', 'DESCARTADA')
        AND d.fecha_actualizacion >= NOW() - INTERVAL '30 days'
  );

-- 3) Índice para que la verificación de "últimos 30 días" sea rápida:
CREATE INDEX IF NOT EXISTS idx_recomendacion_producto_decision
    ON public.recomendacion_producto (id_tienda, id_producto, estado, fecha_actualizacion);
