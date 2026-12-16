-- =========================================================
-- VendingMiniMarket
-- Unificar nombres de acción en bitacora_auditoria
-- =========================================================
-- El panel de Bitácora (bitacora/bitacora.php) mostraba la misma
-- acción repetida en el filtro porque el código usaba nombres
-- distintos para la misma operación en módulos diferentes:
--
--   CREACION  (api/incidencias/guardar.php, api/usuarios/guardar.php)
--             -> ya unificado en el código a 'CREAR'
--   EDICION   (api/usuarios/guardar.php)
--             -> ya unificado en el código a 'EDITAR'
--   CONFIRMAR_RECEPCION  (nombre anterior en api/compras/recepciones.php,
--             reemplazado hace tiempo por 'REGISTRAR_RECEPCION', pero las
--             filas ya guardadas en la base de datos seguían con el
--             nombre viejo)
--
-- Este script normaliza una sola vez las filas históricas para que
-- coincidan con los nombres que ya usa el código actual. Es seguro
-- volver a ejecutarlo: tras la primera ejecución no quedan filas con
-- los valores viejos, por lo que los UPDATE siguientes no afectan
-- ninguna fila.
-- =========================================================

BEGIN;

UPDATE public.bitacora_auditoria
SET accion = 'CREAR'
WHERE accion = 'CREACION';

UPDATE public.bitacora_auditoria
SET accion = 'EDITAR'
WHERE accion = 'EDICION';

UPDATE public.bitacora_auditoria
SET accion = 'REGISTRAR_RECEPCION'
WHERE accion = 'CONFIRMAR_RECEPCION';

COMMIT;
