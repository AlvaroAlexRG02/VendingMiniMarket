# Respaldo automático de la base de datos

## Situación actual

Hoy el respaldo (`pg_dump` vía Docker) se genera manualmente desde **Respaldos**
(`respaldo/respaldo.php`) o ejecutando `scripts/ejecutar_respaldo_automatico.php`
en la PC de un compañero, porque es la única máquina con Docker Desktop
disponible para correr `scripts/generar_respaldo.php` (usa
`docker run ... pg_dump` para evitar el desfase de versión entre el cliente
`pg_dump` y el Postgres de Supabase). El archivo `.sql` queda en
`respaldo/archivos` de esa PC; la tabla `respaldo` solo guarda la referencia
como texto.

## Automatización con GitHub Actions (self-hosted runner)

`.github/workflows/respaldo-cron.yml` dispara el respaldo todos los días a
las 00:15 hora de Costa Rica (también se puede ejecutar manualmente desde la
pestaña **Actions** del repositorio con "Run workflow").

Un runner **hospedado por GitHub** (como el que usa
`.github/workflows/recomendaciones-cron.yml`) corre en la nube de GitHub y no
puede escribir archivos en una PC específica. Para seguir guardando el
respaldo en el mismo lugar de siempre, sin subirlo a ningún servicio externo,
el workflow usa un **runner self-hosted** registrado en esa PC: GitHub solo
avisa cuándo ejecutar el job, pero el trabajo (Docker, PHP, el archivo `.sql`)
ocurre íntegramente en esa máquina, igual que hoy.

### 1. Registrar el runner en GitHub

1. En el repositorio: **Settings → Actions → Runners → New self-hosted
   runner → Windows**.
2. Copie el token de registro que muestra esa pantalla (es de un solo uso y
   expira a los pocos minutos).
3. En la PC de tu compañero, cree una carpeta **aparte** del proyecto (por
   ejemplo `C:\actions-runner`) y siga los pasos que GitHub muestra ahí
   mismo para descargar y extraer el runner.
4. Configúrelo con la etiqueta que usa el workflow:

   ```powershell
   .\config.cmd --url https://github.com/AlvaroAlexRG02/VendingMiniMarket `
     --token <EL_TOKEN_QUE_MOSTRÓ_GITHUB> `
     --labels respaldo-vendingminimarket `
     --name respaldo-pc-isaac
   ```

### 2. Dejarlo corriendo de forma confiable

Docker Desktop en Windows necesita una sesión de usuario con la que inició
sesión; por eso **no se recomienda instalar el runner como Windows Service
con la cuenta del sistema** (`LocalSystem`), porque normalmente no tiene
acceso al demonio de Docker Desktop de ese usuario.

La forma más simple y confiable:

1. Configure Windows para iniciar sesión automáticamente con la cuenta de tu
   compañero al encender la PC (o deje la sesión siempre iniciada).
2. Configure Docker Desktop para iniciarse al iniciar sesión (**Settings →
   General → Start Docker Desktop when you log in**).
3. Cree una tarea en el **Programador de tareas de Windows** que, al iniciar
   sesión ese usuario, ejecute `run.cmd` dentro de la carpeta del runner
   (`C:\actions-runner\run.cmd`). Esto mantiene el runner escuchando mientras
   la PC esté encendida, sin depender de que alguien lo inicie manualmente.
4. Mantenga esa PC encendida (no en suspensión) en el horario del respaldo.

Si el runner no está disponible a las 00:15, GitHub deja el job en cola y lo
ejecuta en cuanto el runner vuelve a conectarse — no se pierde, pero puede
correr más tarde ese día.

### 3. Verificar

- En `respaldo-pc-isaac` debe aparecer **Idle** en Settings → Actions →
  Runners.
- Desde la pestaña **Actions**, ejecute manualmente "Generar respaldo
  automático de la base de datos" (`workflow_dispatch`) y confirme que el job
  corre en ese runner, que Docker genera el `.sql` en `respaldo/archivos` y
  que aparece un registro nuevo en **Respaldos** dentro de la aplicación.

### Mantenimiento

- Si la ruta del proyecto en esa PC cambia, actualice
  `working-directory` en `.github/workflows/respaldo-cron.yml`.
- Si PHP no se detecta automáticamente, agregue la ruta correcta del
  `php.exe` de esa instalación de XAMPP a la lista `$rutasPhp` del mismo
  workflow.
- Si se reemplaza esa PC por otra, repita el registro del runner (paso 1) en
  la máquina nueva con la misma etiqueta `respaldo-vendingminimarket`.
