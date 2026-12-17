-- Ejecutar en una copia aislada de PostgreSQL 17. Ver docs/InventarioUnificado.md.
-- Un único bloque atómico. Sin selección de modo, base de pruebas y operador válido, se detiene.
DO $inventario$
DECLARE
  modo text := current_setting('vmm.modo',true);
  operador bigint := nullif(current_setting('vmm.operador',true),'')::bigint;
  origen record;
  mov bigint;
  antes bigint;
  despues bigint;
  evento text := 'UNIFICAR_INVENTARIO_V1';
BEGIN
  IF current_database() NOT IN ('inventario_pruebas','vmm_demo') OR
     modo IS NULL OR modo NOT IN ('conservar','demo') THEN
    RAISE EXCEPTION 'Solo se admite una copia inventario_pruebas o vmm_demo con modo conservar o demo.';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.usuario WHERE id_usuario=operador AND estado AND id_rol=1) THEN
    RAISE EXCEPTION 'Seleccione un administrador activo de la copia en vmm.operador.';
  END IF;
  PERFORM set_config('lock_timeout','5s',true);
  LOCK TABLE public.tienda, public.ubicacion_inventario, public.maquina, public.usuario_tienda,
    public.relacion_abastecimiento, public.pedido, public.conteo_inventario,
    public.movimiento_inventario, public.existencia, public.alerta_inventario,
    public.recomendacion_producto IN SHARE ROW EXCLUSIVE MODE;
  IF EXISTS (SELECT 1 FROM public.bitacora_auditoria WHERE accion=evento AND entidad='INVENTARIO') THEN
    RAISE NOTICE 'La unificación ya está registrada. Se conservan también los cambios posteriores.';
    RETURN;
  END IF;

  -- Identificar por claves y verificar los nombres antes de cambiar las etiquetas.
  -- La tienda Prueba y su máquina ya no existen en las copias más recientes.
  -- Si aún están presentes, comprobar su identidad antes de desactivarlas.
  IF (SELECT count(*) FROM public.tienda WHERE estado AND tipo='TIENDA' AND
       (id_tienda,nombre) IN ((1,'Ultrapark 1'),(2,'Ultrapark 2'),(3,'UltraLag'),(3,'Ultralag'))) <> 3 OR
    EXISTS (SELECT 1 FROM public.tienda WHERE estado AND id_tienda NOT IN (1,2,3,7)) OR
    EXISTS (SELECT 1 FROM public.tienda WHERE id_tienda=7 AND
       (nombre IS DISTINCT FROM 'Prueba' OR tipo IS DISTINCT FROM 'TIENDA')) OR
    EXISTS (SELECT 1 FROM public.maquina WHERE id_maquina=7 AND id_tienda IS DISTINCT FROM 7) OR
    (SELECT count(*) FROM public.ubicacion_inventario WHERE estado) <> 7 OR
    (SELECT count(*) FROM public.ubicacion_inventario WHERE estado AND id_maquina IS NULL AND
       (id_ubicacion,id_tienda,tipo) IN ((1,1,'BODEGA'),(2,1,'EXHIBICION'),(3,2,'BODEGA'),
        (4,2,'EXHIBICION'),(9,1,'TIENDA'),(10,2,'TIENDA'),(11,3,'TIENDA'))) <> 7 THEN
    RAISE EXCEPTION 'Cambió el mapa de tiendas o ubicaciones. Revíselo antes de continuar.';
  END IF;
  IF EXISTS (SELECT 1 FROM public.usuario_tienda WHERE id_tienda=7 AND estado) OR
     EXISTS (SELECT 1 FROM public.maquina WHERE id_tienda=7 AND estado AND id_maquina<>7) OR
     EXISTS (SELECT 1 FROM public.maquina_producto WHERE id_maquina=7 AND estado) OR
     EXISTS (SELECT 1 FROM public.venta_manual WHERE id_tienda=7) OR
     EXISTS (SELECT 1 FROM public.venta_nayax WHERE id_tienda=7) OR
     EXISTS (SELECT 1 FROM public.existencia e JOIN public.ubicacion_inventario u USING(id_ubicacion)
             WHERE u.id_tienda=7 AND e.cantidad<>0) THEN
    RAISE EXCEPTION 'Hay vínculos operativos en Prueba. Revisar antes de desactivarla.';
  END IF;
  IF EXISTS (SELECT 1 FROM public.existencia WHERE id_ubicacion IN (1,2,3,4) AND cantidad<0)
    OR EXISTS (SELECT 1 FROM public.movimiento_inventario WHERE estado='PENDIENTE'
        AND (id_ubicacion_origen IN (1,2,3,4) OR id_ubicacion_destino IN (1,2,3,4)
             OR tipo_movimiento='AJUSTE'))
    OR EXISTS (SELECT 1 FROM public.pedido WHERE id_ubicacion IN (1,2,3,4)
        AND estado IN ('PENDIENTE','EN_CAMINO','PARCIAL'))
    OR EXISTS (SELECT 1 FROM public.conteo_inventario WHERE id_ubicacion IN (1,2,3,4) AND estado='BORRADOR') THEN
    RAISE EXCEPTION 'Hay saldos negativos en origen u operaciones abiertas que requieren revisión.';
  END IF;
  CREATE TEMP TABLE vmm_base ON COMMIT DROP AS
    SELECT u.id_tienda,CASE u.id_tienda WHEN 1 THEN 9 WHEN 2 THEN 10 ELSE 11 END id_ubicacion,
        e.id_producto,sum(e.cantidad)::integer cantidad,max(e.stock_minimo) minimo
    FROM public.existencia e JOIN public.ubicacion_inventario u USING(id_ubicacion)
    WHERE u.estado GROUP BY 1,2,3;
  SELECT sum(cantidad) INTO antes FROM vmm_base;

  -- Cada ubicación se vacía mediante un traslado con sus saldos de origen y destino.
  FOR origen IN SELECT * FROM (VALUES(1,9),(2,9),(3,10),(4,10)) p(id,destino)
  LOOP
    IF EXISTS (SELECT 1 FROM public.existencia WHERE id_ubicacion=origen.id AND cantidad>0) THEN
      INSERT INTO public.movimiento_inventario(id_usuario,id_usuario_autoriza,id_ubicacion_origen,
          id_ubicacion_destino,tipo_movimiento,motivo,estado,fecha_confirmacion,fecha_autorizacion)
        VALUES(operador,operador,origen.id,origen.destino,'TRASLADO','Consolidación interna de inventario',
               'CONFIRMADO',now(),now()) RETURNING id_movimiento INTO mov;
      INSERT INTO public.detalle_movimiento(id_movimiento,id_producto,cantidad,saldo_origen_anterior,
          saldo_origen_resultante,saldo_destino_anterior,saldo_destino_resultante)
        SELECT mov,e.id_producto,e.cantidad,e.cantidad,0,coalesce(d.cantidad,0),coalesce(d.cantidad,0)+e.cantidad
        FROM public.existencia e LEFT JOIN public.existencia d
          ON d.id_ubicacion=origen.destino AND d.id_producto=e.id_producto
        WHERE e.id_ubicacion=origen.id AND e.cantidad>0;
    END IF;
    INSERT INTO public.existencia AS actual(id_ubicacion,id_producto,cantidad,stock_minimo)
      SELECT origen.destino,id_producto,cantidad,stock_minimo FROM public.existencia WHERE id_ubicacion=origen.id
      ON CONFLICT(id_ubicacion,id_producto) DO UPDATE
        SET cantidad=actual.cantidad+excluded.cantidad,
            stock_minimo=greatest(actual.stock_minimo,excluded.stock_minimo),fecha_actualizacion=now();
    UPDATE public.existencia SET cantidad=0,fecha_actualizacion=now() WHERE id_ubicacion=origen.id;
  END LOOP;
  IF EXISTS (SELECT FROM vmm_base b LEFT JOIN public.existencia e USING(id_ubicacion,id_producto)
             WHERE e.cantidad IS DISTINCT FROM b.cantidad OR e.stock_minimo IS DISTINCT FROM b.minimo) THEN
     RAISE EXCEPTION 'No coincide el saldo o el mínimo por producto y tienda.';
  END IF;
  UPDATE public.ubicacion_inventario SET estado=false WHERE id_ubicacion IN(1,2,3,4);
  UPDATE public.maquina SET estado=false WHERE id_maquina=7 AND id_tienda=7;
  UPDATE public.tienda SET estado=false,es_principal=false WHERE id_tienda=7;
  UPDATE public.tienda SET nombre=CASE id_tienda WHEN 1 THEN 'Ultra 1' WHEN 2 THEN 'Ultra 2' ELSE 'Ultralag' END,
    ubicacion=CASE WHEN id_tienda=3 AND ubicacion='UltraLag' THEN 'Ultralag' ELSE ubicacion END
    WHERE id_tienda IN(1,2,3);
  UPDATE public.ubicacion_inventario u SET nombre=t.nombre FROM public.tienda t
    WHERE u.id_tienda=t.id_tienda AND u.id_ubicacion IN (9,10,11);
  -- Las rutas por máquina con destino de prueba se suspenden. No se borran equipos ni planogramas.
  UPDATE public.relacion_abastecimiento SET estado=false
    WHERE estado AND (id_tienda_origen=7 OR id_tienda_destino=7 OR id_maquina_destino IN(1,6,7)
      OR (id_tienda_destino IS NOT NULL AND (id_tienda_origen,id_tienda_destino)
          NOT IN ((1,2),(2,1),(1,3),(2,3))));
  INSERT INTO public.relacion_abastecimiento(id_tienda_origen,id_tienda_destino,estado)
    VALUES (1,2,true),(2,1,true),(1,3,true),(2,3,true)
    ON CONFLICT (id_tienda_origen,id_tienda_destino) WHERE id_tienda_destino IS NOT NULL
    DO UPDATE SET estado=true;

  IF modo='demo' THEN
    -- Nunca atribuir un conteo físico a la simulación. Usar solo las dos excepciones comprobadas.
    IF (SELECT count(*) FROM vmm_base b JOIN public.producto p USING(id_producto)
         WHERE (b.id_ubicacion,b.id_producto,p.nombre,b.cantidad) IN
           ((10,12,'Fanta Kolita 600ml',-1),(10,22,'Gatorade Mora',-2),
            (11,817,'AGUA PURIFICADA ALMA 600ML',16)))<>3 THEN
      RAISE EXCEPTION 'Los productos de la demostración cambiaron. Vuelva a simular.';
    END IF;
    CREATE TEMP TABLE vmm_demo_saldos ON COMMIT DROP AS
      SELECT b.*,greatest(6,minimo+2,least(cantidad,greatest(12,minimo+4))) objetivo
      FROM vmm_base b WHERE (id_ubicacion,id_producto) NOT IN ((10,12),(10,22),(11,817));
    FOR origen IN SELECT DISTINCT id_ubicacion AS id FROM vmm_demo_saldos WHERE objetivo<>cantidad
    LOOP
      INSERT INTO public.movimiento_inventario(id_usuario,id_usuario_autoriza,id_ubicacion_origen,
          tipo_movimiento,motivo,observaciones,estado,fecha_confirmacion,fecha_autorizacion)
        VALUES(operador,operador,origen.id,'AJUSTE','DATOS_DEMO',
               'Ajuste simulado en la copia de pruebas. Sin conteo físico.', 'CONFIRMADO',now(),now())
        RETURNING id_movimiento INTO mov;
      INSERT INTO public.detalle_movimiento(id_movimiento,id_producto,cantidad,saldo_origen_anterior,saldo_origen_resultante)
        SELECT mov,id_producto,abs(objetivo-cantidad),cantidad,objetivo FROM vmm_demo_saldos
        WHERE id_ubicacion=origen.id AND objetivo<>cantidad;
    END LOOP;
    UPDATE public.existencia e SET cantidad=d.objetivo,fecha_actualizacion=now() FROM vmm_demo_saldos d
    WHERE e.id_ubicacion=d.id_ubicacion AND e.id_producto=d.id_producto AND d.cantidad<>d.objetivo;
  END IF;

  -- Cerrar solo alertas que dejaron de corresponder. Conservar gestiones y decisiones.
  CREATE TEMP TABLE vmm_actual ON COMMIT DROP AS
    SELECT u.id_tienda,u.id_ubicacion,u.nombre,e.id_producto,e.cantidad,e.stock_minimo,
      CASE WHEN NOT p.estado THEN NULL WHEN e.cantidad<0 THEN 'negativo'
           WHEN e.cantidad=0 THEN 'cero' WHEN e.cantidad<=e.stock_minimo THEN 'bajo' END tipo
    FROM public.existencia e JOIN public.ubicacion_inventario u USING(id_ubicacion)
      JOIN public.producto p USING(id_producto) WHERE u.estado;
  WITH cerradas AS (
    UPDATE public.alerta_inventario a SET estado='RESUELTA', fecha_actualizacion=now(), fecha_cierre=now()
      WHERE a.id_ubicacion IN (1,2,3,4,9,10,11) AND a.estado<>'RESUELTA'
      AND NOT EXISTS (SELECT 1 FROM vmm_actual b WHERE b.id_ubicacion=a.id_ubicacion
        AND b.id_producto=a.id_producto AND b.tipo=a.tipo_alerta)
      RETURNING id_alerta
  )
  INSERT INTO public.alerta_inventario_gestion(id_alerta,id_usuario,accion,observaciones)
    SELECT id_alerta,operador,'RESUELTA','Cambio de ubicación o de saldo al consolidar.' FROM cerradas;
  WITH nuevas AS (
    INSERT INTO public.alerta_inventario(id_ubicacion,id_producto,tipo_alerta,stock_generacion,stock_minimo_generacion)
      SELECT id_ubicacion,id_producto,tipo,cantidad,stock_minimo FROM vmm_actual WHERE tipo IS NOT NULL
      ON CONFLICT(id_ubicacion,id_producto) WHERE estado<>'RESUELTA' DO NOTHING
      RETURNING id_alerta
  )
  INSERT INTO public.alerta_inventario_gestion(id_alerta,id_usuario,accion,observaciones)
    SELECT id_alerta,operador,'GENERADA','Alerta en ubicación consolidada.' FROM nuevas;
  UPDATE public.alerta_inventario a SET stock_generacion=b.cantidad,stock_minimo_generacion=b.stock_minimo,
      fecha_actualizacion=now() FROM vmm_actual b
    WHERE b.id_ubicacion=a.id_ubicacion AND b.id_producto=a.id_producto AND a.estado<>'RESUELTA'
      AND (a.stock_generacion,a.stock_minimo_generacion) IS DISTINCT FROM (b.cantidad,b.stock_minimo);
  UPDATE public.recomendacion_producto r SET ubicaciones=b.nombre,stock_actual=b.cantidad
    FROM vmm_actual b WHERE r.id_producto=b.id_producto AND r.id_tienda=b.id_tienda
      AND r.estado IN ('PENDIENTE','REVISADA');
  SELECT sum(cantidad) INTO despues FROM vmm_actual;
  IF (SELECT count(*) FROM vmm_actual)<>(SELECT count(*) FROM vmm_base)
    OR (modo='conservar' AND antes IS DISTINCT FROM despues)
    OR (modo='demo' AND (SELECT count(*) FROM vmm_actual WHERE cantidad<0)<>2)
    OR (SELECT count(*) FROM public.tienda WHERE estado)<>3
    OR (SELECT count(*) FROM public.ubicacion_inventario WHERE estado)<>3 THEN
      RAISE EXCEPTION 'Fallaron los controles del inventario unificado.';
  END IF;
  INSERT INTO public.bitacora_auditoria(id_usuario,entidad,accion,valor_anterior,valor_nuevo,resultado,fecha)
    VALUES(operador,'INVENTARIO',evento,jsonb_build_object('unidades',antes,'ubicaciones',7),
      jsonb_build_object('unidades',despues,'modo',modo,'ubicaciones',3,'minimo','mayor por tienda y producto'),
      'EXITOSO',now());
END
$inventario$;
