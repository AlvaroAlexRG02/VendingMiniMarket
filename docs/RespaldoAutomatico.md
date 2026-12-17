# Respaldos de Vending Mini Market

## Qué aparece en la página

En **Respaldos**, Administración y Gerencia General pueden revisar el último intento automático, la fecha de Costa Rica, el historial y los ZIP que pueden descargar. **Actualizar** vuelve a consultar la tabla. Un registro con **Copia local** corresponde al equipo que generó ese archivo. No se suben archivos anteriores por cuenta propia.

El contador toma las fechas consecutivas con al menos un automático exitoso del nuevo flujo. Cuenta desde hoy o desde ayer si aún no hay un éxito hoy. Dos ejecuciones del mismo día cuentan una vez. Las copias manuales y los registros locales quedan fuera del conteo. Si se borra un objeto después de verificarlo, el historial conserva el resultado original y la descarga vuelve a validar el objeto.

## Paso 1 · Probar la rama sin secretos

1. Subir la rama `fix/respaldos-sin-docker`. En **Actions → Respaldos de Vending Mini Market**, verificar **Prueba aislada sin secretos**.
2. Revisar que el trabajo muestre la restauración en una segunda base temporal. Tanto el envío a esa rama como **Run workflow** ejecutan solo la prueba. No crean respaldos reales ni registros en Supabase.
3. En un entorno Linux con PHP 8.3, extensiones PDO PostgreSQL, cURL y ZIP con AES, Node, Python 3, OpenSSL y las herramientas de PostgreSQL en el PATH, se puede repetir con `bash .github/respaldos/probar.sh` como usuario sin privilegios.

## Paso 2 · Revisar antes de activar

- En Supabase revisar **Database → Backups** y el espacio disponible en **Storage**. Los respaldos administrados del proveedor son independientes del historial de la aplicación.
- En SQL Editor ejecutar esta consulta de lectura. Verificar que la referencia admita al menos 97 caracteres y que existan las tablas de historial y auditoría.

```sql
SELECT current_setting('server_version') AS version_postgresql,
       to_regclass('public.respaldo') AS historial,
       to_regclass('public.bitacora_auditoria') AS bitacora,
       (SELECT character_maximum_length FROM information_schema.columns
         WHERE table_schema='public' AND table_name='respaldo'
           AND column_name='referencia') AS limite_referencia;
```

- Revisar el uso de `public` en el proyecto. El ZIP contiene el esquema y los datos de la aplicación en `public`, sin propietarios ni permisos globales. Los archivos de Storage, facturas adjuntas, roles de PostgreSQL y esquemas administrados como Auth requieren sus propios mecanismos de recuperación.
- Preparar en el mismo proyecto el bucket **privado** `respaldos-vmm`. Restringir lectura y escritura a servicios autorizados. Configurar el límite de tamaño según los archivos reales. Acordar una retención y revisar el espacio periódicamente. No hay borrado automático.
- Guardar la clave del ZIP en un gestor de contraseñas y mantener una copia independiente. Sin esa clave, ni el equipo ni la aplicación podrán extraer el SQL. Conservar también las claves anteriores al rotar.
- Los respaldos antiguos que hayan quedado versionados en Git requieren una revisión independiente. No publicar SQL, ZIP ni claves en el repositorio.

## Paso 3 · Configurar ambiente y permisos

En **Settings → Environments** crear `respaldos` con despliegues restringidos a `main`. Revisar quién puede modificar los flujos. Configurar las variables sin compartir los valores en el chat, en capturas o en el código.

| Configuración | Dónde va | Contenido |
| --- | --- | --- |
| `DB_HOST`, `DB_USER`, `DB_PASSWORD` | Secretos de ese entorno | Conexión de sesión de Supabase, puerto 5432 y base postgres. Usar un usuario de respaldo con lectura de todos los datos necesarios, acceso a las secuencias y escritura en historial y bitácora. |
| `VMM_SUPABASE_REF` | Secretos de GitHub y variables cifradas en DigitalOcean | Identificador de 20 caracteres del proyecto. |
| `VMM_STORAGE_KEY` | Secretos de GitHub y variables cifradas en DigitalOcean | Clave privada de servidor de Supabase de tipo `sb_secret_`. Tiene privilegios amplios. Crear claves separadas por servicio para poder revocarlas individualmente. |
| `VMM_ZIP_KEY` | Secretos de GitHub y variables cifradas en DigitalOcean | Contraseña aleatoria de al menos 24 caracteres para el ZIP AES-256. |
| `VMM_PG_DUMP` | Opcional en DigitalOcean o Laragon | Ruta al ejecutable nativo de pg_dump si no está en el PATH. |

La automatización detecta la versión mayor de PostgreSQL mediante la conexión configurada y prepara el cliente compatible en GitHub; admite versiones 15 a 18. No requiere configurar `VMM_PG_MAJOR`. La consulta y la descarga de la página funcionan sin instalar PostgreSQL en la computadora de Isaac. El botón **Generar respaldo** sí requiere `pg_dump` compatible, `proc_open` y PHP con cURL y ZIP AES en el servidor que atiende el botón. Comprobarlo antes de desplegar. Para DigitalOcean conservar las variables de conexión existentes y verificar que usen una conexión de sesión o directa.

## Paso 4 · Validar en el proyecto

1. En un entorno autorizado de prueba, generar una copia manual desde la página. Comprobar que llegue al bucket privado, que aparezca una sola fila y que la bitácora registre el mismo resultado.
2. Descargar el ZIP desde la página con una cuenta autorizada. Abrir con una herramienta compatible con ZIP AES-256, como 7-Zip, y la contraseña de la copia.
3. Usar una base vacía y aislada, con los requisitos de funciones y extensiones del proyecto. Restaurar mediante un cliente psql actualizado y compatible. Verificar el destino antes de ejecutar y comparar tablas y datos de control.

```sh
psql -X -h 127.0.0.1 -d vmm_prueba_vacia -v ON_ERROR_STOP=1 --single-transaction -f vending.sql
```

4. Tras validar la nueva solución, integrar en `main` y desplegar con los ajustes del equipo. El cron solicita un respaldo diario a las 02:00 de Costa Rica. La hora de inicio puede variar. Evitar que un proceso local anterior duplique el cron.
5. Revisar tres días seguidos con **AUTOMATICO / EXITOSO** en la página, además de descargar y restaurar una muestra real en un entorno aislado. Si falla la conexión o GitHub no inicia el trabajo, puede faltar una fila. Revisar también Actions.
6. Si falla el almacenamiento, el sistema guarda el intento como fallido cuando la base admite escritura. Si se guardó el objeto y luego falló el registro, comprobar los archivos del bucket antes de reintentar.
