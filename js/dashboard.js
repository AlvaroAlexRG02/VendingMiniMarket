/*
 * Dashboard — HU-48.
 *
 * Consume api/dashboard/dashboard.php. La API entrega la vista consolidada
 * para Administrador y Gerente, y solo la ubicación autorizada para el
 * personal operativo; aquí solo se dibuja lo que la API devuelve.
 */
(function () {
    'use strict';

    const API = '../api/dashboard/dashboard.php';
    const $ = (id) => document.getElementById(id);

    let secuencia = 0;

    document.addEventListener('DOMContentLoaded', iniciar);

    const { escapar, moneda, monedaCorta, entero, fechaLocal, fechaCorta, barras, columnas } = window.VMComun;

    function texto(id, valor) {
        const elemento = $(id);
        if (elemento) elemento.textContent = valor;
    }

    async function consultar() {
        const consulta = new URLSearchParams({ accion: 'resumen', fecha: $('fechaDashboard').value || fechaLocal() });
        const idTienda = $('filtroTiendaDashboard').value;
        if (idTienda) consulta.set('id_tienda', idTienda);

        const respuesta = await fetch(`${API}?${consulta}`, { credentials: 'same-origin' });
        const json = await respuesta.json().catch(() => null);

        if (!respuesta.ok || !json || !json.success) {
            throw new Error((json && json.message) || 'No se pudo cargar el dashboard.');
        }

        return json.data;
    }

    function llenarTiendas(datos) {
        const select = $('filtroTiendaDashboard');
        if (select.dataset.listo) return;

        select.innerHTML = (datos.puede_elegir_tienda ? '<option value="">Todas las tiendas</option>' : '') +
            datos.tiendas.map((t) => `<option value="${t.id_tienda}">${escapar(t.nombre)}</option>`).join('');
        select.disabled = !datos.puede_elegir_tienda;
        select.dataset.listo = '1';
    }

    function dibujarTendencia(datos) {
        const contenedor = $('tendenciaVentasDashboard');
        if (!contenedor) return;

        contenedor.innerHTML = columnas(
            datos.tendencia.map((d) => ({ etiqueta: fechaCorta(d.fecha), valor: d.ingresos, texto: monedaCorta(d.ingresos) })),
            { color: 'color-verde' }
        );
    }

    function dibujarVentasPorTienda(datos) {
        const panel = $('panelVentasTiendaDashboard');
        if (!panel) return;

        const mostrar = datos.consolidado && datos.por_tienda.length > 1 && !$('filtroTiendaDashboard').value;
        panel.hidden = !mostrar;
        if (!mostrar) return;

        $('barrasVentasTiendaDashboard').innerHTML = barras(
            datos.por_tienda.map((t) => ({ etiqueta: t.tienda, valor: t.total, texto: `${moneda(t.total)} · ${entero(t.ventas)} venta(s)` })),
            'verde'
        );
    }

    function dibujarMovimientos(movimientos) {
        const cuerpo = $('tablaMovimientosDashboard');
        if (!cuerpo) return;

        if (!movimientos.ultimos.length) {
            cuerpo.innerHTML = `
                <tr><td colspan="5">
                    <div class="estado-vacio-tabla">
                        <i class="fa-solid fa-arrow-right-arrow-left"></i>
                        <strong>No hay movimientos en este día</strong>
                        <span>Los movimientos del día seleccionado aparecerán aquí.</span>
                    </div>
                </td></tr>`;
            return;
        }

        cuerpo.innerHTML = movimientos.ultimos.map((m) => `
            <tr>
                <td>${escapar(new Date(m.fecha).toLocaleString('es-CR'))}</td>
                <td>${escapar(m.tipo)}${m.estado === 'PENDIENTE' ? ' <span class="badge badge-naranja">Pendiente</span>' : ''}</td>
                <td>${escapar(m.descripcion)}</td>
                <td>${escapar(m.referencia)}</td>
                <td>${escapar(m.usuario)}</td>
            </tr>`).join('');
    }

    function actualizarSubtitulo() {
        const select = $('filtroTiendaDashboard');
        const tienda = select.options[select.selectedIndex]?.textContent || 'Todas las tiendas';
        texto('mensajeBienvenidaDashboard', tienda);
    }

    function dibujarAlertas(alertas) {
        const lista = $('listaAlertasDashboard');
        if (!lista) return;

        const activas = alertas ? Number(alertas.activas ?? alertas.pendientes) || 0 : 0;

        lista.innerHTML = activas
            ? `<div class="alerta-dashboard">
                    <strong>${entero(activas)} alerta(s) activa(s)</strong>
                    <span>Revísalas para evitar quedarte sin producto.</span>
                    <a class="boton boton-azul" href="../alertas/alertas.html">Revisar alertas</a>
               </div>`
            : `<div class="estado-vacio-tabla">
                    <i class="fa-regular fa-circle-check"></i>
                    <strong>Todo en orden</strong>
                    <span>No hay alertas activas.</span>
               </div>`;
    }

    /*
     * "Requiere atención": lo urgente va primero en el dashboard.
     * La API ya entrega los asuntos ordenados de mayor a menor gravedad.
     */
    function dibujarUrgente(urgente, consolidado) {
        const lista = $('listaUrgenteDashboard');
        const panel = $('panelUrgenteDashboard');
        const contador = $('contadorUrgenteDashboard');
        if (!lista || !panel) return;

        const asuntos = Array.isArray(urgente) ? urgente : [];
        panel.classList.toggle('sin-pendientes', !asuntos.length);

        if (contador) {
            contador.hidden = !asuntos.length;
            contador.textContent = asuntos.length === 1 ? '1 asunto' : `${asuntos.length} asuntos`;
        }

        if (!asuntos.length) {
            lista.innerHTML = `
                <div class="urgente-ok">
                    <i class="fa-regular fa-circle-check"></i>
                    <div>
                        <strong>Todo en orden</strong>
                        <span>${consolidado
                            ? 'Sin existencias negativas, respaldos fallidos ni ventas sin costo.'
                            : 'Sin existencias negativas en tu ubicación.'}</span>
                    </div>
                </div>`;
            return;
        }

        lista.innerHTML = asuntos.map((a) => `
            <article class="item-urgente urgente-${escapar(a.nivel)}">
                <div class="item-urgente-icono"><i class="${escapar(a.icono)}"></i></div>
                <div class="item-urgente-texto">
                    <strong>${escapar(a.titulo)}</strong>
                    <span>${escapar(a.detalle)}</span>
                </div>
                <a class="boton boton-borde item-urgente-accion" href="${escapar(a.enlace)}">
                    ${escapar(a.accion)}
                    <i class="fa-solid fa-chevron-right"></i>
                </a>
            </article>`).join('');
    }

    function dibujar(datos) {
        const v = datos.ventas;
        actualizarSubtitulo();
        dibujarUrgente(datos.urgente, datos.consolidado);

        texto('totalVentasDashboard', moneda(v.total));
        texto('detalleVentasDashboard', `${entero(v.unidades)} unidad(es) · ${entero(v.ventas)} venta(s) confirmada(s)`);

        if (datos.utilidad) {
            texto('utilidadDashboard', moneda(datos.utilidad.valor));
            texto('detalleUtilidadDashboard', `Margen ${datos.utilidad.margen.toLocaleString('es-CR')}% sobre ventas sin IVA`);
        }

        const inv = datos.inventario;
        texto('stockCriticoDashboard', entero(inv.criticos));
        texto('detalleStockDashboard', `${entero(inv.agotados)} agotado(s) · ${entero(inv.bajo_minimo)} bajo mínimo${inv.negativos ? ` · ${entero(inv.negativos)} negativo(s)` : ''}`);

        texto('totalMovimientosDashboard', entero(datos.movimientos.total));
        $('stockCriticoDashboard').closest('.tarjeta-estadistica').classList.toggle('borde-verde', !inv.criticos);
        $('stockCriticoDashboard').closest('.tarjeta-estadistica').classList.toggle('borde-naranja', inv.criticos > 0);
        if (!inv.criticos) texto('detalleStockDashboard', 'Todo el inventario está en orden');

        dibujarAlertas(datos.alertas);

        dibujarTendencia(datos);
        dibujarVentasPorTienda(datos);
        dibujarMovimientos(datos.movimientos);
    }

    async function cargar() {
        const numero = ++secuencia;

        try {
            const datos = await consultar();
            if (numero !== secuencia) return;
            llenarTiendas(datos);
            dibujar(datos);
        } catch (error) {
            if (numero !== secuencia) return;
            texto('mensajeBienvenidaDashboard', error.message);
            const lista = $('listaUrgenteDashboard');
            if (lista) lista.innerHTML = `<div class="urgente-cargando">${escapar(error.message)}</div>`;
        }
    }

    async function iniciar() {
        if (!$('totalVentasDashboard')) return;

        const fecha = $('fechaDashboard');
        if (!fecha.value) fecha.value = fechaLocal();
        fecha.max = fechaLocal();

        // La primera carga también llena el selector de tiendas.
        await cargar();

        fecha.addEventListener('change', cargar);
        $('botonHoyDashboard').addEventListener('click', () => { fecha.value = fechaLocal(); cargar(); });
        $('botonAyerDashboard').addEventListener('click', () => {
            const ayer = new Date();
            ayer.setDate(ayer.getDate() - 1);
            fecha.value = fechaLocal(ayer);
            cargar();
        });
        $('filtroTiendaDashboard').addEventListener('change', cargar);
    }
})();
