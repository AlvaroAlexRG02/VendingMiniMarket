# Inventario por tienda

La rama se preparó a partir de `main` en `970f29e`. Importar los commits incorpora PHP, JavaScript, las vistas y los archivos de prueba. Git no ejecuta el SQL. La consolidación solo se ensayó en una base local aislada con PostgreSQL 17. La aplicación que se use para las pruebas también debe apuntar a esa copia.

## Qué se conserva

| Tienda en la copia | ID de tienda | Ubicación que se usa | Ubicaciones que se consolidan | Puede trasladar a |
|---|---:|---:|---|---|
| Ultra 1 | 1 | 9 | 1 y 2 | Ultra 2, Ultralac |
| Ultra 2 | 2 | 10 | 3 y 4 | Ultra 1, Ultralac |
| Ultralac | 3 | 11 | Se conserva la 11 | Solo recibe |

La tienda 3 se llamaba UltraLag. Se mantienen sus identificadores. El movimiento original y su detalle siguen en el historial. Los traslados internos de consolidación dejan los saldos anteriores en cero y las ubicaciones 1 a 4 inactivas. El mínimo de cada producto es el mayor de sus mínimos en esa tienda. Este criterio permite revisar los 166 casos con diferencias.

Las copias recientes ya pueden venir sin la tienda Prueba. Si aún existe, se inactiva junto con su máquina de prueba y se deshabilitan rutas obsoletas. Se comprueban los identificadores antes de hacer cambios. Bodega Ultralag ya estaba inactiva. Se conservan las cuentas, los pedidos, las ventas y los registros históricos. El SQL no aprueba recepciones pendientes. Actualiza las ubicaciones y el saldo de las recomendaciones pendientes o revisadas. Conserva las decisiones cerradas. La limpieza de recomendaciones de otro módulo queda fuera de este procedimiento.

Las reglas de traslado de la aplicación dependen de los ID de las tres tiendas. Cada envío requiere una ruta habilitada, un rol permitido y acceso a ambas tiendas. Esta versión está pensada para usarse junto al inventario consolidado. Integrar solo el código en producción antes de consolidar dejaría los saldos en bodegas y exhibiciones, con los traslados entre esas ubicaciones restringidos.

## Ensayo rápido de un respaldo local

Usá PostgreSQL 17 en tu computadora y un archivo `vending.sql` de confianza, extraído del ZIP propio del proyecto, fuera del repositorio. La prueba utiliza la conexión local a 127.0.0.1, crea `inventario_pruebas` si hace falta y se detiene si la base ya contiene tablas. La restauración del esquema público, la consolidación y el ajuste de demostración se revierten al finalizar. La base vacía permanece. Para simular el registro se utiliza el primer administrador activo de la copia.

Desde la raíz del proyecto en PowerShell, ajustá la ruta si guardaste el respaldo en otra carpeta.

```powershell
$archivo = (Resolve-Path "$HOME\Downloads\vending.sql" -ErrorAction Stop).Path
& "$env:ProgramFiles\PostgreSQL\17\bin\psql.exe" -X -h 127.0.0.1 -p 5432 -U postgres -d postgres -v "respaldo=$archivo" -f ".\basededatos\EnsayarRespaldoLocal.psql"
```

El mensaje `ENSAYO OK` confirma los controles sobre esa copia. Los totales dependen de la fecha del respaldo. Antes de preparar una demostración persistente verificá si corresponde conservar las existencias o simular ajustes.

## Ensayo en PowerShell con una copia local

Usá una copia recién restaurada de la base del proyecto en PostgreSQL 17, denominada `vmm_demo` o `inventario_pruebas`. Dejá la aplicación desconectada durante la prueba SQL. Los ensayos se revierten con `ROLLBACK`, aunque las secuencias pueden avanzar. La copia contiene información del proyecto y debe permanecer fuera de Git. Usá un usuario local con permisos sobre la copia. El administrador de la aplicación que registra el ensayo debe existir y estar activo.

Desde la raíz del proyecto, verificá la conexión y revisá el diagnóstico.

```powershell
$pg = @('-X','-h','127.0.0.1','-p','5432','-U','postgres','-d','vmm_demo','-v','ON_ERROR_STOP=1')
psql @pg -c "SELECT current_database(), inet_server_addr(), current_user, version()"
psql @pg -f .\basededatos\RevisarInventario.sql
psql @pg -c "SELECT id_usuario FROM public.usuario WHERE estado AND id_rol=1 ORDER BY id_usuario"
```

Si tu instalación local usa otro puerto o usuario de PostgreSQL, ajustá los parámetros de conexión. El diagnóstico es de solo lectura. Incluye inventario, negativos, productos sin ambos códigos, recepciones reservadas y rutas. Revisá especialmente los pedidos 13 y 16. Contrastá las 880 y 190 unidades recibidas con sus comprobantes. Las 35 pendientes de confirmación del pedido 16 ya se descuentan de la cantidad disponible para recibir.

Para ensayar los dos modos sin guardar las filas, ingresá uno de los ID de administrador de la consulta anterior. Si aparece un error, detenete y revisá el primer mensaje. No se deben eliminar los controles del script.

```powershell
$operador = Read-Host 'ID del administrador activo en la copia'
psql @pg -v "operador=$operador" -f .\basededatos\ProbarInventarioUnificado.psql
```

El ensayo primero consolida sin modificar el total de cada producto por tienda. Luego prueba los ajustes de demostración y ejecuta el bloque dos veces para detectar duplicaciones. Cada fase se revierte por separado.

| Tienda | Productos por tienda | Unidades conservadas | Unidades de demostración | Negativos en la demostración |
|---|---:|---:|---:|---:|
| Ultra 1 | 758 | 18.437 | 10.503 | 0 |
| Ultra 2 | 956 | 14.060 | 11.490 | 2 |
| Ultralac | 282 | 6.133 | 3.857 | 0 |
| Total | 1.996 | 38.630 | 25.850 | 2 |

Cifras observadas en la muestra de 2.164 registros de existencia del 17 de diciembre de 2026. El total de productos cuenta una vez cada combinación de tienda y producto. Antes de normalizar había 231 saldos negativos. Los resultados pueden variar si cambió la base.

## Preparar la copia para navegar

Solo después de revisar el ensayo, elegí **un modo** para la copia local. `conservar` mantiene las unidades netas por producto y tienda, incluidos los negativos. `demo` consolida y simula cantidades. Para cambiar de modo, restaurá otra copia limpia. La marca de bitácora impide aplicar dos veces la consolidación.

```powershell
$modo = 'demo'
if ($operador -notmatch '^[1-9][0-9]*$') { throw 'Revisá el ID del administrador' }
if ($modo -notin @('conservar','demo')) { throw 'Modo inválido' }
psql @pg -1 -c "SET LOCAL vmm.operador='$operador'" -c "SET LOCAL vmm.modo='$modo'" -f .\basededatos\InventarioUnificado.sql
if ($LASTEXITCODE -ne 0) { throw 'Revisá el primer error de PostgreSQL' }
psql @pg -f .\basededatos\RevisarInventario.sql
```

El modo de demostración acota el saldo entre el mayor de 6 y el mínimo más 2, y el mayor de 12 y el mínimo más 4. Los movimientos quedan identificados como `DATOS_DEMO`. Se conservan tres saldos concretos para probar la interfaz. Estas cantidades simuladas carecen de valor como conteo físico. El script se detiene en otras bases, si cambió el mapa original o si detecta operaciones incompatibles. La vuelta al estado inicial del laboratorio se hace restaurando la copia previa.

## Comprobaciones en la aplicación

1. Revisá las tres tiendas en Inventario y Movimientos con un administrador. Con un encargado asignado a una sola tienda, verificá que solo vea lo autorizado. Revisá las asignaciones múltiples en Usuarios.
2. En Salida elegí Agua Alma de Ultralac. La disponibilidad es de 16 unidades. Probá 999 y luego 10. La tabla debe rechazar 999 y permitir agregar solo 6 más después de las 10. Verificá que editar o quitar el renglón actualice el saldo.
3. En Traslado comprobá las cuatro rutas. Al cambiar de origen se limpia el destino. Un dependiente no puede trasladar entre tiendas. Una venta manual tampoco puede consumir más de lo disponible.
4. En Ultra 2 buscá Fanta Kolita 600 ml con −1 y Gatorade Mora con −2. Solicitá un ajuste de Fanta a 5. Si se rechaza permanece en −1. Si se aprueba el cambio es +6 y pasa a stock bajo porque su mínimo era 5. Al superar el mínimo la alerta se resuelve.
5. En otra copia de prueba importá ventas de Nayax. El filtro de negativos muestra el saldo previsto antes de confirmar. La simulación con 19 unidades vendidas y 16 disponibles deja −3. Repetir el archivo o solapar el período debe conservar ese saldo.
6. Compará Dashboard y la campana bajo el mismo usuario y alcance. Se cuentan las alertas pendientes y atendidas. El historial conserva las resueltas.

La verificación local utilizó saldos y mínimos de la muestra, usuarios de prueba, estructuras de tablas reproducidas en el laboratorio y pedidos y ventas simulados. No certifica la restauración de un respaldo de producción. Antes de planear una migración real hay que comprobar la restauración de una copia completa y validar el inventario físico. No se incluyen datos, contraseñas ni respaldos en el paquete.
