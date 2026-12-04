-- Agrega el origen de la incidencia (HU-56.3), para diferenciar en el
-- listado las incidencias creadas automáticamente al aceptar una
-- recomendación de baja rotación o una alternativa de producto, de las
-- reportadas manualmente por un usuario. No modifica catálogo, inventario,
-- precios ni compras: solo deja una tarea de seguimiento visible y marcada.
--
-- Requiere que ya exista la tabla public.incidencia.

BEGIN;

ALTER TABLE public.incidencia
    ADD COLUMN IF NOT EXISTS origen VARCHAR(20) NOT NULL DEFAULT 'MANUAL';

COMMIT;
