const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const pagina = fs.readFileSync('respaldo/respaldo.php', 'utf8');
const script = pagina.split('<script>')[1].split('</script>')[0];
const elementos = {};
const registro = (id, fecha, tipo='AUTOMATICO', estado='EXITOSO', local=false) => ({
    id_respaldo:id, fecha_inicio:fecha, tipo, estado, usuario:'A <img>', local,
    archivo:estado==='EXITOSO' && !local ? 'ejemplo.zip' : null
});
const datos = [
    registro(5,'2026-03-15 16:29:00-06','MANUAL'),
    registro(4,'2026-03-15 00:15:00-06'),
    registro(3,'2026-03-14 23:55:00-06'),
    registro(2,'2026-03-13 00:15:00-06','AUTOMATICO','FALLIDO'),
    registro(1,'2026-03-12 00:15:00-06','AUTOMATICO','EXITOSO',true)
];
const clock=Date.parse('2026-03-16T05:59:59Z');
let filas = datos.slice();
let descarga, fallo=false;
const contexto = {
    document: {
        getElementById(id) {
            assert.ok(pagina.includes('id="'+id+'"'));
            return elementos[id] ??= {
                addEventListener(ev,cb){this[ev]=cb;},classList:{toggle(){}},scrollIntoView(){}
            };
        },
        querySelector:()=>({content:'ejemplo'}),
        createElement:()=>({click(){descarga=this.download;}})
    },
    Date:class extends Date {static now(){return clock;}},
    Paginador:{crear:()=>({paginar:arr=>arr,reiniciar(){}})},
    URL:{createObjectURL:()=>'',revokeObjectURL(){}},setTimeout:f=>f(),console:{error(){ }},
    async fetch(url, opciones) {
        if (url.endsWith('/listar.php')) return {ok:true,json:async()=>({success:true,data:filas})};
        if (url.endsWith('/registrar.php')) {
            assert.equal(opciones.headers['X-CSRF-Token'],'ejemplo');
            filas.unshift(registro(6,'2026-03-15 20:00:00-06','MANUAL','FALLIDO'));
            return {ok:false,json:async()=>({success:false,message:'Falló la copia'})};
        }
        assert.equal(url,'../api/respaldo/descargar.php?id=4');
        return {ok:!fallo,headers:{get:()=> 'application/zip'},blob:async()=>({size:100})};
    }
};
vm.createContext(contexto);
vm.runInContext(script, contexto);
(async()=>{
    await vm.runInContext('cargarRespaldos()',contexto);
    const e=elementos;
    assert.equal(e.diasRespaldados.textContent,'2');
    assert.equal(e.fechaUltimoRespaldo.textContent,vm.runInContext('formatearFecha(respaldosCargados[1].fecha_inicio)',contexto));
    const tabla=e.tablaRespaldos.innerHTML;
    assert.equal((tabla.match(/Descargar ZIP/g)||[]).length,3);
    assert.match(tabla,/Copia local/);
    assert.match(tabla,/Sin descarga/);
    assert.match(tabla,/&lt;img&gt;/);
    assert.doesNotMatch(tabla,/<img>/);
    const click={target:{closest:()=>({dataset:{id:'4'}})}};
    await e.tablaRespaldos.click(click);
    assert.equal(descarga,'ejemplo.zip');
    fallo=true;
    descarga=null;
    await e.tablaRespaldos.click(click);
    assert.equal(descarga,null);
    assert.match(e.mensajeRespaldo.textContent,/No se pudo verificar/);
    await e.btnRegistrarRespaldo.click();
    assert.equal(filas[0].estado,'FALLIDO');
    assert.equal(e.diasRespaldados.textContent,'2');
    assert.match(e.mensajeRespaldo.textContent,/Falló la copia/);
    assert.equal(e.btnRegistrarRespaldo.disabled,false);
    filas = [datos[1], datos[1], datos[2], registro(9,'2026-03-13 03:00:00-06')];
    await vm.runInContext('cargarRespaldos()',contexto);
    assert.equal(e.diasRespaldados.textContent,'3');
    filas = [filas[3]];
    await vm.runInContext('cargarRespaldos()',contexto);
    assert.equal(e.diasRespaldados.textContent,'0');
    filas = [];
    await vm.runInContext('cargarRespaldos()',contexto);
    assert.match(e.tablaRespaldos.innerHTML,/No hay respaldos/);
    assert.equal(e.diasRespaldados.textContent,'0');
    console.log('OK. Historial, hora de Costa Rica, días seguidos, descarga, errores, copia local y lista vacía.');
})().catch(e=>{console.error(e);process.exitCode=1;});
