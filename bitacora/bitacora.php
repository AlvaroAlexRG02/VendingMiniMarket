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
    echo "Acceso no autorizado.";
    exit;
}

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

$nombreUsuario = $_SESSION["usuario"]["nombre"] ?? "";
$apellidoUsuario = $_SESSION["usuario"]["apellido"] ?? "";

$nombreCompleto = trim(
    $nombreUsuario . " " . $apellidoUsuario
);

if ($nombreCompleto === "") {
    $nombreCompleto = "Usuario";
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <meta
        name="description"
        content="Bitácora de auditoría | Vending Mini Market"
    >

    <title>Bitácora | Vending Mini Market</title>

    <?php vmEstilosGlobales(); ?>


</head>


<body class="pagina-app">


    <!-- =====================================================
         BARRA LATERAL
    ====================================================== -->

    <?php vmBarraLateral(); ?>


    <!-- =====================================================
         COLUMNA PRINCIPAL
    ====================================================== -->

    <div class="columna-principal">


        <!-- =================================================
             BARRA SUPERIOR
        ================================================== -->

        <?php vmBarraSuperior(); ?>


        <!-- =================================================
             CONTENIDO
        ================================================== -->

        <section class="contenido-app">


            <!-- =================================================
                 ENCABEZADO DE PÁGINA
            ================================================== -->

            <div class="encabezado-pagina">

                <div>

                    <h1>

                        <i class="fa-solid fa-clipboard-list"></i>

                        Bitácora de auditoría

                    </h1>


                    <p>

                        Consulta de acciones y eventos registrados
                        en el sistema.

                    </p>

                </div>

            </div>


            <!-- =================================================
                 FILTROS
            ================================================== -->

            <section class="panel">


                <div class="panel-encabezado">

                    <div>

                        <h2>

                            <i class="fa-solid fa-filter"></i>

                            Filtros de consulta

                        </h2>


                        <p class="descripcion-panel">

                            Utiliza los filtros para consultar
                            los registros de auditoría.

                        </p>

                    </div>

                </div>


                <form
                    id="formularioFiltros"
                    class="barra-filtros"
                >


                    <div class="grupo-formulario">

                        <label for="usuario">

                            Usuario

                        </label>


                        <select
                            id="usuario"
                            class="selector-filtro"
                        >

                            <option value="">

                                Todos los usuarios

                            </option>

                        </select>

                    </div>


                    <div class="grupo-formulario">

                        <label for="fechaInicio">

                            Fecha inicial

                        </label>


                        <input
                            type="date"
                            id="fechaInicio"
                            class="selector-filtro"
                        >

                    </div>


                    <div class="grupo-formulario">

                        <label for="fechaFin">

                            Fecha final

                        </label>


                        <input
                            type="date"
                            id="fechaFin"
                            class="selector-filtro"
                        >

                    </div>


                    <div class="grupo-formulario">

                        <label for="entidad">

                            Módulo

                        </label>


                        <select
                            id="entidad"
                            class="selector-filtro"
                        >

                            <option value="">

                                Todos los módulos

                            </option>

                        </select>

                    </div>


                    <div class="grupo-formulario">

                        <label for="accion">

                            Acción

                        </label>


                        <select
                            id="accion"
                            class="selector-filtro"
                        >

                            <option value="">

                                Todas las acciones

                            </option>

                        </select>

                    </div>


                    <div class="grupo-formulario">

                        <label for="resultado">

                            Resultado

                        </label>


                        <select
                            id="resultado"
                            class="selector-filtro"
                        >

                            <option value="">

                                Todos los resultados

                            </option>


                            <option value="EXITOSO">

                                Exitoso

                            </option>


                            <option value="ERROR">

                                Error

                            </option>

                        </select>

                    </div>


                    <div class="acciones-modal-producto">

                        <button
                            type="submit"
                            class="boton boton-azul"
                        >

                            <i class="fa-solid fa-magnifying-glass"></i>

                            Buscar

                        </button>


                        <button
                            type="button"
                            id="botonLimpiar"
                            class="boton boton-borde"
                        >

                            <i class="fa-solid fa-rotate-left"></i>

                            Limpiar

                        </button>

                    </div>

                </form>

            </section>


            <!-- =================================================
                 MENSAJE
            ================================================== -->

            <p
                id="mensajeBitacora"
                aria-live="polite"
            ></p>


            <!-- =================================================
                 REGISTROS
            ================================================== -->

            <section class="panel">


                <div class="panel-encabezado">

                    <div>

                        <h2>

                            <i class="fa-solid fa-clock-rotate-left"></i>

                            Registros de auditoría

                        </h2>


                        <p class="descripcion-panel">

                            Historial de acciones realizadas
                            dentro del sistema.

                        </p>

                    </div>

                    <button
                        type="button"
                        class="boton-plegar-panel"
                        data-plegar-panel
                        aria-expanded="true"
                        title="Comprimir / expandir"
                    >
                        <span>Comprimir</span>
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>

                </div>


                <div class="cuerpo-panel-plegable" id="cuerpoRegistrosBitacora">

                <div class="contenedor-tabla" id="contenedorTablaBitacora">


                    <table class="tabla-datos">


                        <thead>

                            <tr>

                                <th>

                                    Fecha

                                </th>


                                <th>

                                    Usuario

                                </th>


                                <th>

                                    Tienda

                                </th>


                                <th>

                                    Módulo

                                </th>


                                <th>

                                    Acción

                                </th>


                                <th>

                                    Resultado

                                </th>


                                <th>

                                    IP

                                </th>

                            </tr>

                        </thead>


                        <tbody id="tablaBitacora">


                            <tr>

                                <td
                                    colspan="7"
                                    class="estado-vacio-productos"
                                >

                                    <i class="fa-solid fa-spinner fa-spin"></i>

                                    Cargando registros...

                                </td>

                            </tr>


                        </tbody>


                    </table>

                </div>

                </div>

            </section>


        </section>

    </div>


    <!-- =====================================================
         JAVASCRIPT
    ====================================================== -->

    <script src="../js/paginador.js"></script>
    <script src="../js/app.js"></script>


    <script>

        const formularioFiltros =
            document.getElementById("formularioFiltros");

        const botonLimpiar =
            document.getElementById("botonLimpiar");

        const tablaBitacora =
            document.getElementById("tablaBitacora");

        const mensajeBitacora =
            document.getElementById("mensajeBitacora");


        /*
         * Formatea la fecha recibida
         * desde PostgreSQL.
         */

        function formatearFecha(fecha) {

            if (!fecha) {

                return "-";

            }


            const fechaObjeto =
                new Date(fecha);


            if (
                Number.isNaN(
                    fechaObjeto.getTime()
                )
            ) {

                return fecha;

            }


            return fechaObjeto.toLocaleString("es-CR");

        }


        /*
         * Escapa contenido HTML para evitar
         * insertar directamente datos provenientes
         * de la base de datos.
         */

        function escaparHTML(valor) {

            if (
                valor === null ||
                valor === undefined
            ) {

                return "";

            }


            return String(valor)
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");

        }


        /*
         * La bitácora guarda módulos y acciones en código
         * (por ejemplo CONCILIACION_VENTA, APROBAR_AJUSTE)
         * porque así quedan registrados en la base de datos.
         * Estos diccionarios traducen esos códigos a nombres
         * legibles para mostrarlos en los filtros y en la tabla;
         * el valor que se filtra sigue siendo el código original.
         */

        const ETIQUETAS_MODULO = {
            VENTA_MANUAL: "Venta manual",
            CONCILIACION_VENTA: "Conciliación de ventas",
            PRODUCTO: "Producto",
            IMPORTACION_NAYAX: "Importación Nayax",
            CIERRE_DIARIO: "Cierre diario",
            CONTEO_INVENTARIO: "Conteo de inventario",
            MOVIMIENTO_INVENTARIO: "Movimiento de inventario",
            ALERTA_INVENTARIO: "Alerta de inventario",
            EXISTENCIA: "Existencias",
            UBICACION: "Ubicación",
            RELACION_ABASTECIMIENTO: "Relación de abastecimiento",
            CATEGORIA: "Categoría",
            PROVEEDOR: "Proveedor",
            MARGEN: "Margen de precio",
            PEDIDO: "Pedido de compra",
            FACTURA: "Factura de compra",
            MAQUINA: "Máquina",
            INCIDENCIA: "Incidencia",
            RESPALDO: "Respaldo del sistema",
            USUARIO: "Usuario",
            CONFIGURACION_INVENTARIO: "Configuración de inventario",
            RESUMEN_INVENTARIO: "Resumen de inventario",
            RECOMENDACION_PRODUCTO: "Recomendación de producto",
            RECOMENDACION_PRODUCTO_ALTERNATIVA: "Alternativa de recomendación"
        };

        const ETIQUETAS_ACCION = {
            CREAR: "Creación",
            CREACION: "Creación",
            EDITAR: "Edición",
            EDICION: "Edición",
            EJECUCION: "Ejecución",
            INICIO_SESION: "Inicio de sesión",
            ACTIVAR: "Activación",
            INACTIVAR: "Desactivación",
            ACTUALIZACION: "Actualización",
            ACTUALIZAR_ESTADO: "Actualización de estado",
            CAMBIO_ESTADO: "Cambio de estado",
            CIERRE_SESION: "Cierre de sesión",
            REGISTRAR: "Registro",
            GENERAR: "Generación",
            GENERACION: "Generación automática",
            GENERACION_RESPALDO: "Generación de respaldo",
            OBSERVACION: "Observación registrada",
            AJUSTAR_INVENTARIO: "Ajuste de inventario",
            CONFIRMAR: "Confirmación",
            CIERRE: "Cierre",
            RECIERRE: "Recierre",
            REAPERTURA: "Reapertura",
            REGISTRAR_CONTEO: "Registro de conteo",
            SOLICITAR_AJUSTE: "Solicitud de ajuste",
            APROBAR_AJUSTE: "Ajuste aprobado",
            RECHAZAR_AJUSTE: "Ajuste rechazado",
            ATENDIDA: "Marcada como atendida",
            CERRADA: "Cerrada",
            DESCARTADA: "Descartada",
            CONFIGURAR_STOCK_MINIMO: "Configuración de stock mínimo",
            SALIDA: "Salida",
            TRASLADO: "Traslado",
            BAJA: "Baja de inventario",
            ENVIAR_APROBACION: "Enviado a aprobación",
            APROBAR: "Aprobación",
            RECHAZAR: "Rechazo",
            ANULAR: "Anulación",
            ENVIAR_A_REVISION: "Enviado a revisión",
            REGISTRAR_RECEPCION: "Registro de recepción",
            CONFIRMAR_RECEPCION: "Registro de recepción",
            MODIFICAR: "Modificación",
            CONFIGURAR: "Configuración",
            RESTABLECIMIENTO_ASISTIDO: "Restablecimiento asistido",
            RESTABLECIMIENTO_CONTRASENA: "Restablecimiento de contraseña",
            CAMBIO_CONTRASENA_INICIAL: "Cambio de contraseña inicial",
            CAMBIO_CONTRASENA_TEMPORAL: "Cambio de contraseña temporal",
            EXPLICACION_IA: "Explicación generada por IA",
            CAMBIO_UMBRAL: "Cambio de umbral",
            ALTERNATIVA_DECISION: "Decisión sobre alternativa"
        };


        /*
         * Si aparece un código nuevo que todavía no está en el
         * diccionario, se muestra "humanizado" (sin guiones bajos
         * y con mayúscula inicial) en vez de dejarlo en mayúsculas
         * tal cual se guarda en la base de datos.
         */

        function humanizarCodigo(valor) {

            const texto =
                String(valor).toLowerCase().replace(/_/g, " ");

            return texto.charAt(0).toUpperCase() + texto.slice(1);

        }


        function etiquetaModulo(valor) {

            if (!valor) {

                return "-";

            }

            return ETIQUETAS_MODULO[valor] || humanizarCodigo(valor);

        }


        function etiquetaAccion(valor) {

            if (!valor) {

                return "-";

            }

            return ETIQUETAS_ACCION[valor] || humanizarCodigo(valor);

        }


        /*
         * Carga las opciones de los filtros.
         */

        async function cargarOpcionesFiltros() {

            try {

                const respuesta =
                    await fetch(
                        "../api/bitacora/opciones.php"
                    );


                const datos =
                    await respuesta.json();


                if (
                    !respuesta.ok ||
                    !datos.success
                ) {

                    console.error(
                        datos.message ||
                        "No fue posible cargar las opciones."
                    );

                    return;

                }


                /*
                 * Usuarios
                 */

                const selectUsuario =
                    document.getElementById("usuario");


                datos.usuarios.forEach(
                    function (usuario) {

                        const opcion =
                            document.createElement("option");


                        opcion.value =
                            usuario.id_usuario;


                        opcion.textContent =
                            usuario.usuario;


                        selectUsuario.appendChild(
                            opcion
                        );

                    }
                );


                /*
                 * Entidades / módulos
                 */

                const selectEntidad =
                    document.getElementById("entidad");


                datos.entidades
                    .map(
                        function (entidad) {

                            return {
                                valor: entidad.entidad,
                                etiqueta: etiquetaModulo(entidad.entidad)
                            };

                        }
                    )
                    .sort(
                        function (a, b) {

                            return a.etiqueta.localeCompare(b.etiqueta, "es");

                        }
                    )
                    .forEach(
                        function (modulo) {

                            const opcion =
                                document.createElement("option");


                            opcion.value =
                                modulo.valor;


                            opcion.textContent =
                                modulo.etiqueta;


                            selectEntidad.appendChild(
                                opcion
                            );

                        }
                    );


                /*
                 * Acciones
                 */

                const selectAccion =
                    document.getElementById("accion");


                datos.acciones
                    .map(
                        function (accion) {

                            return {
                                valor: accion.accion,
                                etiqueta: etiquetaAccion(accion.accion)
                            };

                        }
                    )
                    .sort(
                        function (a, b) {

                            return a.etiqueta.localeCompare(b.etiqueta, "es");

                        }
                    )
                    .forEach(
                        function (accion) {

                            const opcion =
                                document.createElement("option");


                            opcion.value =
                                accion.valor;


                            opcion.textContent =
                                accion.etiqueta;


                            selectAccion.appendChild(
                                opcion
                            );

                        }
                );


            } catch (error) {

                console.error(
                    "Error cargando opciones:",
                    error
                );

            }

        }


        /*
         * Carga los registros de la bitácora.
         */

        let filtrosAplicados = "";

        const paginador = Paginador.crear({
            despuesDe: "#contenedorTablaBitacora",
            unidad: "eventos",
            alCambiar: function (pagina) {
                cargarBitacora(pagina, true);
            }
        });

        async function cargarBitacora(pagina, conservarFiltros) {

            pagina = pagina || 1;


            tablaBitacora.innerHTML = `

                <tr>

                    <td
                        colspan="7"
                        class="estado-vacio-productos"
                    >

                        <i class="fa-solid fa-spinner fa-spin"></i>

                        Cargando registros...

                    </td>

                </tr>

            `;


            mensajeBitacora.textContent = "";


            const parametros =
                new URLSearchParams(
                    conservarFiltros ? filtrosAplicados : ""
                );


            const usuario =
                document.getElementById("usuario").value;


            const fechaInicio =
                document.getElementById("fechaInicio").value;


            const fechaFin =
                document.getElementById("fechaFin").value;


            const entidad =
                document.getElementById("entidad").value;


            const accion =
                document.getElementById("accion").value;


            const resultado =
                document.getElementById("resultado").value;


            if (!conservarFiltros && usuario) {

                parametros.append(
                    "usuario",
                    usuario
                );

            }


            if (!conservarFiltros && fechaInicio) {

                parametros.append(
                    "fecha_inicio",
                    fechaInicio
                );

            }


            if (!conservarFiltros && fechaFin) {

                parametros.append(
                    "fecha_fin",
                    fechaFin
                );

            }


            if (!conservarFiltros && entidad) {

                parametros.append(
                    "entidad",
                    entidad
                );

            }


            if (!conservarFiltros && accion) {

                parametros.append(
                    "accion",
                    accion
                );

            }


            if (!conservarFiltros && resultado) {

                parametros.append(
                    "resultado",
                    resultado
                );

            }


            if (!conservarFiltros) {
                filtrosAplicados = parametros.toString();
            }

            parametros.set("pagina", pagina);
            parametros.set("por_pagina", 15);

            try {

                const respuesta =
                    await fetch(
                        "../api/bitacora/listar.php?" +
                        parametros.toString()
                    );


                const datos =
                    await respuesta.json();


                if (
                    !respuesta.ok ||
                    !datos.success
                ) {

                    tablaBitacora.innerHTML = `

                        <tr>

                            <td
                                colspan="7"
                                class="estado-vacio-productos"
                            >

                                No fue posible cargar
                                la bitácora.

                            </td>

                        </tr>

                    `;


                    mensajeBitacora.textContent =
                        datos.message ||
                        "No fue posible consultar los registros.";


                    return;

                }


                const registros =
                    datos.data || [];

                paginador.actualizar(
                    Number(datos.total ?? registros.length),
                    Number(datos.pagina || pagina)
                );


                if (registros.length === 0) {

                    tablaBitacora.innerHTML = `

                        <tr>

                            <td
                                colspan="7"
                                class="estado-vacio-productos"
                            >

                                <i class="fa-solid fa-clipboard-list"></i>

                                No se encontraron registros.

                            </td>

                        </tr>

                    `;


                    return;

                }


                tablaBitacora.innerHTML =
                    registros.map(
                        function (registro) {

                            return `

                                <tr>

                                    <td>

                                        ${escaparHTML(
                                            formatearFecha(
                                                registro.fecha
                                            )
                                        )}

                                    </td>


                                    <td>

                                        <strong>

                                            ${escaparHTML(
                                                registro.usuario || "-"
                                            )}

                                        </strong>

                                    </td>


                                    <td>

                                        ${escaparHTML(
                                            registro.tienda || "-"
                                        )}

                                    </td>


                                    <td>

                                        <span class="etiqueta-tabla">

                                            ${escaparHTML(
                                                etiquetaModulo(registro.entidad)
                                            )}

                                        </span>

                                    </td>


                                    <td>

                                        ${escaparHTML(
                                            etiquetaAccion(registro.accion)
                                        )}

                                    </td>


                                    <td>

                                        <span class="estado-badge">

                                            ${escaparHTML(
                                                registro.resultado || "-"
                                            )}

                                        </span>

                                    </td>


                                    <td>

                                        ${escaparHTML(
                                            registro.ip_origen || "-"
                                        )}

                                    </td>

                                </tr>

                            `;

                        }
                    ).join("");


            } catch (error) {

                console.error(error);


                tablaBitacora.innerHTML = `

                    <tr>

                        <td
                            colspan="7"
                            class="estado-vacio-productos"
                        >

                            <i class="fa-solid fa-triangle-exclamation"></i>

                            No fue posible comunicarse
                            con el servidor.

                        </td>

                    </tr>

                `;

            }

        }


        /*
         * Buscar registros.
         */

        formularioFiltros.addEventListener(
            "submit",
            function (evento) {

                evento.preventDefault();

                paginador.reiniciar();

                cargarBitacora(1);

            }
        );


        /*
         * Limpiar filtros.
         */

        botonLimpiar.addEventListener(
            "click",
            function () {

                formularioFiltros.reset();

                paginador.reiniciar();

                cargarBitacora(1);

            }
        );


        /*
         * Cargar información al abrir la página.
         */

        cargarOpcionesFiltros();

        cargarBitacora();

    </script>


</body>

</html>
