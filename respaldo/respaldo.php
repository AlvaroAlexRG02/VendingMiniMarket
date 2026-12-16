<?php

require_once __DIR__ . "/../config/session.php";
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/permisos.php";
require_once __DIR__ . "/../config/layout.php";

if (!isset($_SESSION["usuario"])) {
    header("Location: ../index/index.html");
    exit;
}

if (!esAdministradorOGerente()) {
    http_response_code(403);
    exit("Acceso no autorizado.");
}

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

$_SESSION['csrf_respaldo'] ??= bin2hex(random_bytes(32));

$nombreUsuario = trim(
    ($_SESSION["usuario"]["nombre"] ?? "") . " " .
    ($_SESSION["usuario"]["apellido"] ?? "")
);
$nombreUsuario = $nombreUsuario !== "" ? $nombreUsuario : "Usuario";
$rolUsuario = $_SESSION["usuario"]["nombre_rol"] ?? "Usuario";

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Gestión de respaldos de Vending Mini Market">
    <meta name="csrf-respaldo" content="<?= htmlspecialchars($_SESSION['csrf_respaldo'], ENT_QUOTES, 'UTF-8') ?>">
    <title>Respaldos | Vending Mini Market</title>
    <?php vmEstilosGlobales(); ?>
    <style>
        .respaldo-encabezado {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 24px;
        }
        .respaldo-encabezado h1 { margin: 0 0 8px; }
        .respaldo-encabezado p { margin: 0; color: #64748b; }
        .respaldo-tarjeta {
            padding: 24px;
            margin-bottom: 24px;
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, .04);
        }
        .respaldo-tarjeta h2 { margin: 0 0 20px; font-size: 18px; }
        .respaldo-resumen {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px;
        }
        .respaldo-dato {
            min-width: 0;
            padding: 20px;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
        }
        .respaldo-dato h3 { margin: 0 0 12px; color: #64748b; font-size: 14px; }
        .respaldo-dato p { margin: 0; color: #1e293b; font-size: 16px; font-weight: 600; overflow-wrap: anywhere; }
        .respaldo-tabla { width: 100%; overflow-x: auto; }
        .respaldo-tabla table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        .respaldo-tabla th, .respaldo-tabla td { padding: 13px 15px; text-align: left; border-bottom: 1px solid #e5e7eb; }
        .respaldo-tabla th { background: #f8fafc; color: #334155; font-weight: 600; }
        .respaldo-tabla tbody tr:hover { background: #f8fafc; }
        .respaldo-mensaje { margin: 0 0 16px; color: #b91c1c; }
        #btnRegistrarRespaldo:disabled { opacity: .7; cursor: wait; }
        .estado-badge { display: inline-block; padding: 4px 9px; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .estado-exito { background: #dcfce7; color: #166534; }
        .estado-error { background: #fee2e2; color: #991b1b; }
        .estado-proceso { background: #fef3c7; color: #92400e; }
        .estado-neutral { background: #e2e8f0; color: #334155; }
        @media (max-width: 900px) { .respaldo-resumen { grid-template-columns: 1fr; } }
        @media (max-width: 600px) {
            .respaldo-encabezado { align-items: flex-start; flex-direction: column; }
            .respaldo-tarjeta { padding: 16px; }
        }
        .respaldo-acciones { display:flex; flex-wrap:wrap; gap:10px; }
        .respaldo-tarjeta h2 { color:var(--azul-marino); }
        .respaldo-tarjeta .respaldo-nota { color:#526177; font-size:14px; margin:16px 0 0; }
        .respaldo-tabla table { font-size:14px; }
        .respaldo-tabla td { white-space:normal; }
        .respaldo-tabla tr:last-child td { border-bottom:0; }
        .respaldo-descarga { display:inline-flex; align-items:center; gap:6px; padding:8px 12px;
            border-radius:8px; background:#eaf1fe; color:#194bb3; font:inherit; font-weight:600;
            border:1px solid transparent; cursor:pointer; white-space:nowrap; }
        .respaldo-descarga:hover { border-color:currentColor; }
        .respaldo-descarga:disabled { cursor:wait; opacity:.65; }
        .respaldo-no-disponible { color:#64748b; }
        .respaldo-mensaje:empty { display:none; }
        .respaldo-mensaje.exito { color:#166534; }
        @media(max-width:1100px) {
            .respaldo-tabla table, .respaldo-tabla tbody, .respaldo-tabla tr { display:block; }
            .respaldo-tabla thead { position:absolute; clip-path:inset(50%); width:1px; height:1px; overflow:hidden; }
            .respaldo-tabla tr { border-top:1px solid #d5dce6; padding:12px 0; }
            .respaldo-tabla td { display:flex; align-items:center; gap:12px; padding:6px 0; border:0;
                text-align:right; justify-content:space-between; overflow-wrap:anywhere; }
            .respaldo-tabla td[data-campo]::before { content:attr(data-campo); font-weight:600; text-align:left; }
        }
    </style>
</head>
<body class="pagina-app">
    <?php vmBarraLateral(); ?>

    <div class="columna-principal">
        <?php vmBarraSuperior(); ?>

        <main class="contenido-app">
            <section class="encabezado-pagina respaldo-encabezado">
                <div>
                    <h1><i class="fa-solid fa-database"></i> Gestión de respaldos</h1>
                    <p>Consultá los respaldos y descargá las copias verificadas.</p>
                </div>
                <div class="respaldo-acciones">
                    <button type="button" id="btnActualizar" class="boton boton-borde">Actualizar</button>
                    <button type="button" id="btnRegistrarRespaldo" class="boton boton-azul">
                        <i class="fa-solid fa-database"></i> Generar respaldo
                    </button>
                </div>
            </section>

            <p id="mensajeRespaldo" class="respaldo-mensaje" role="status" aria-live="polite"></p>

            <section class="respaldo-tarjeta" aria-labelledby="tituloUltimoRespaldo">
                <h2 id="tituloUltimoRespaldo"><i class="fa-solid fa-clock-rotate-left"></i> Último respaldo automático</h2>
                <div class="respaldo-resumen">
                    <div class="respaldo-dato"><h3>Fecha y hora de Costa Rica</h3><p id="fechaUltimoRespaldo">Cargando...</p></div>
                    <div class="respaldo-dato"><h3>Estado</h3><p id="estadoUltimoRespaldo">Cargando...</p></div>
                    <div class="respaldo-dato"><h3>Días seguidos con copia verificada</h3><p id="diasRespaldados">Cargando...</p></div>
                </div>
                <p class="respaldo-nota">El conteo incluye solo respaldos automáticos verificados en la nube. Las copias manuales quedan en el historial.</p>
            </section>

            <section class="respaldo-tarjeta" aria-labelledby="tituloHistorialRespaldos">
                <h2 id="tituloHistorialRespaldos"><i class="fa-solid fa-list"></i> Historial de respaldos</h2>
                <div class="respaldo-tabla" id="contenedorTablaRespaldos">
                    <table>
                        <thead>
                            <tr><th>Fecha</th><th>Tipo</th><th>Estado</th><th>Cobertura</th><th>Usuario</th><th>Archivo</th></tr>
                        </thead>
                        <tbody id="tablaRespaldos">
                            <tr><td colspan="6">Cargando respaldos...</td></tr>
                        </tbody>
                    </table>
                </div>
                <p class="respaldo-nota">Para abrir un ZIP necesitás la clave de respaldo. Las copias locales se conservan en el equipo donde se generaron.</p>
            </section>
        </main>
    </div>

    <script src="../js/paginador.js"></script>
    <script src="../js/app.js"></script>
    <script>
        const fechaUltimoRespaldo = document.getElementById("fechaUltimoRespaldo");
        const estadoUltimoRespaldo = document.getElementById("estadoUltimoRespaldo");
        const diasRespaldados = document.getElementById("diasRespaldados");
        const actualizar = document.getElementById("btnActualizar");
        const tablaRespaldos = document.getElementById("tablaRespaldos");
        const mensajeRespaldo = document.getElementById("mensajeRespaldo");
        const botonRegistrarRespaldo = document.getElementById("btnRegistrarRespaldo");

        let respaldosCargados = [];

        const paginador = Paginador.crear({
            despuesDe: "#contenedorTablaRespaldos",
            unidad: "respaldos",
            alCambiar: renderRespaldos
        });

        function escaparHTML(valor) {
            return String(valor ?? "")
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }

        function formatearFecha(fecha) {
            if (!fecha) return "-";
            const fechaObjeto = new Date(fecha);
            return Number.isNaN(fechaObjeto.getTime())
                ? String(fecha)
                : fechaObjeto.toLocaleString("es-CR", {
                    timeZone: "America/Costa_Rica", dateStyle: "short", timeStyle: "short"
                });
        }

        function formatearEstado(estado) {
            const valor = String(estado || "-");
            const normalizado = valor.toUpperCase();
            let clase = "estado-neutral";
            if (normalizado.includes("EXITOS") || normalizado.includes("COMPLET")) {
                clase = "estado-exito";
            } else if (normalizado.includes("ERROR") || normalizado.includes("FALL")) {
                clase = "estado-error";
            } else if (normalizado.includes("PROCES")) {
                clase = "estado-proceso";
            }
            return `<span class="estado-badge ${clase}">${escaparHTML(valor)}</span>`;
        }

        // La fecha de negocio en Costa Rica se mantiene en UTC-6 todo el año.
        function contarDias(automaticos, ahora = Date.now()) {
            const diaCR = ms => Math.floor((ms - 6 * 3600000) / 86400000);
            const dias = new Set(automaticos.filter(r => r.estado === "EXITOSO" && r.archivo)
                .map(r => diaCR(Date.parse(r.fecha_inicio))).filter(Number.isFinite));
            let ultimo = diaCR(ahora);
            if (!dias.has(ultimo)) ultimo--;
            let total = 0;
            while (dias.has(ultimo - total)) total++;
            return total;
        }

        function mostrarArchivo(r) {
            if (r.archivo && r.estado === "EXITOSO" && Number.isSafeInteger(Number(r.id_respaldo))) {
                return `<button type="button" class="respaldo-descarga" data-id="${Number(r.id_respaldo)}"
                    title="${escaparHTML(r.archivo)}"><i class="fa-solid fa-download"></i>Descargar ZIP</button>`;
            }
            return `<span class="respaldo-no-disponible">${r.local ? "Copia local" : "Sin descarga"}</span>`;
        }

        function mensaje(texto, exito = false) {
            mensajeRespaldo.classList.toggle("exito", exito);
            mensajeRespaldo.textContent = texto;
        }

        tablaRespaldos.addEventListener("click", async evento => {
            const boton = evento.target.closest("button[data-id]");
            if (!boton) return;
            const fila = respaldosCargados.find(r => String(r.id_respaldo) === boton.dataset.id);
            if (!fila?.archivo) return;
            boton.disabled = true;
            mensaje("");
            try {
                const resp = await fetch("../api/respaldo/descargar.php?id=" + encodeURIComponent(boton.dataset.id), {cache:"no-store"});
                if (!resp.ok || !resp.headers.get("content-type")?.startsWith("application/zip")) {
                    throw new Error("No se pudo verificar la copia. Revisá tu sesión y el almacenamiento.");
                }
                const blob = await resp.blob();
                if (!blob.size) throw new Error("La copia está vacía.");
                const enlace = document.createElement("a");
                enlace.href = URL.createObjectURL(blob);
                enlace.download = fila.archivo;
                enlace.click();
                setTimeout(() => URL.revokeObjectURL(enlace.href), 30000);
            } catch (error) {
                mensaje(error.message);
                mensajeRespaldo.scrollIntoView({block:"nearest"});
            } finally {
                boton.disabled = false;
            }
        });

        async function cargarRespaldos() {
            actualizar.disabled = true;
            try {
                const respuesta = await fetch("../api/respaldo/listar.php", {
                    headers: { "Accept": "application/json" }
                });
                const resultado = await respuesta.json();
                if (!respuesta.ok || !resultado.success) {
                    throw new Error(resultado.message || "No fue posible consultar los respaldos.");
                }

                const respaldos = Array.isArray(resultado.data) ? resultado.data : [];
                if (respaldos.length === 0) {
                    fechaUltimoRespaldo.textContent = "Sin registros";
                    estadoUltimoRespaldo.textContent = "Sin registros";
                    diasRespaldados.textContent = "0";
                    respaldosCargados = [];
                    paginador.paginar(respaldosCargados);
                    tablaRespaldos.innerHTML = '<tr><td colspan="6">No hay respaldos registrados.</td></tr>';
                    return;
                }

                const automaticos = respaldos.filter(r => r.tipo === "AUTOMATICO");
                const ultimo = automaticos[0];
                fechaUltimoRespaldo.textContent = ultimo ? formatearFecha(ultimo.fecha_inicio) : "Sin registros";
                estadoUltimoRespaldo.innerHTML = ultimo ? formatearEstado(ultimo.estado) : "Sin registros";
                diasRespaldados.textContent = String(contarDias(automaticos));
                respaldosCargados = respaldos;
                renderRespaldos();
            } catch (error) {
                console.error("Error consultando respaldos:", error);
                fechaUltimoRespaldo.textContent = "No disponible";
                estadoUltimoRespaldo.textContent = "No disponible";
                diasRespaldados.textContent = "No disponible";
                respaldosCargados = [];
                paginador.paginar([]);
                tablaRespaldos.innerHTML = '<tr><td colspan="6">No fue posible cargar los respaldos.</td></tr>';
                mensaje(error.message || "Error al consultar los respaldos.");
            } finally {
                actualizar.disabled = false;
            }
        }

        function renderRespaldos() {
            tablaRespaldos.innerHTML = paginador.paginar(respaldosCargados).map((respaldo) => `
                <tr>
                    <td data-campo="Fecha">${escaparHTML(formatearFecha(respaldo.fecha_inicio))}</td>
                    <td data-campo="Tipo">${escaparHTML(respaldo.tipo || "-")}</td>
                    <td data-campo="Estado">${formatearEstado(respaldo.estado)}</td>
                    <td data-campo="Cobertura">${escaparHTML(respaldo.cobertura || "-")}</td>
                    <td data-campo="Usuario">${escaparHTML(respaldo.usuario || "-")}</td>
                    <td data-campo="Archivo">${mostrarArchivo(respaldo)}</td>
                </tr>
            `).join("");
        }

        actualizar.addEventListener("click", () => {
            mensaje("");
            paginador.reiniciar();
            cargarRespaldos();
        });
        botonRegistrarRespaldo.addEventListener("click", async () => {
            mensajeRespaldo.textContent = "";
            botonRegistrarRespaldo.disabled = true;
            botonRegistrarRespaldo.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Generando...';

            try {
                const respuesta = await fetch("../api/respaldo/registrar.php", {
                    method: "POST",
                    headers: { "Accept": "application/json",
                        "X-CSRF-Token": document.querySelector('meta[name="csrf-respaldo"]').content }
                });
                const resultado = await respuesta.json();
                if (!respuesta.ok || !resultado.success) {
                    throw new Error(resultado.message || "No fue posible generar el respaldo.");
                }

                mensaje(`Respaldo generado y verificado. ${resultado.archivo} (${resultado.tamano} bytes).`, true);
            } catch (error) {
                console.error("Error generando respaldo:", error);
                mensaje(error.message || "Ocurrió un error al generar el respaldo.");
            } finally {
                paginador.reiniciar();
                await cargarRespaldos();
                botonRegistrarRespaldo.disabled = false;
                botonRegistrarRespaldo.innerHTML = '<i class="fa-solid fa-database"></i> Generar respaldo';
            }
        });

        cargarRespaldos();
    </script>
</body>
</html>
