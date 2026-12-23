(function (ctx) {
'use strict';
const $ = id => document.getElementById(id);
const escape = value => String(value ?? '').replace(/[&<>"']/g, c => '&#'+c.charCodeAt(0)+';');
const normal = s => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9]/g,'');
const money = value => 'Q '+value.toLocaleString('es-GT',{minimumFractionDigits:2,maximumFractionDigits:2});
const round = n => Math.round(n*100)/100;
const key = 'agro.toma.'+ctx.usuario+'.'+ctx.id;
const read = (k, def) => { try {return JSON.parse(localStorage.getItem(key+k)) ?? def} catch {return def} };
function persist(k,v) {
    try {localStorage.setItem(key+k, JSON.stringify(v)); return true}
    catch {notice('No se pudo guardar en este dispositivo.',true); return false}
}
const pending = p => p.estado !== 'contado' || (ctx.cerrada && !p.fecha_conteo);
const balance = p => +(ctx.cerrada ? p.stock_sistema : p.actual);
const diff = p => pending(p) ? -balance(p) : +p.diferencia;
const impact = p => diff(p)*Number(p.costo);
const title = p => escape(p.producto_nombre);
const drafts = read('.drafts',{});
const zones = read('.zones',[]);
const history = read('.history',[]);
const start = Date.now();
let rows, results=[], page=0, selected=0, busy=false, undo=null, noticeTimer, audio;
const limit=30;
const dialog=$('dialogo');
const mode=()=>$('modo')?.value;
const area=()=>zones.find(z=>z.active)?.name || '';
function notice(msg,error=false) {
    clearTimeout(noticeTimer);
    $('aviso').textContent=msg;
    $('aviso').className=error?'error':'';
    if(!error) noticeTimer=setTimeout(()=>$('aviso').textContent='',3200);
    if(audio && read('.sound',false)){
        const osc=audio.createOscillator(), gain=audio.createGain();
        gain.gain.value=.035; osc.frequency.value=error?220:820;
        osc.connect(gain).connect(audio.destination); osc.start(); osc.stop(audio.currentTime+.11);
    }
}
function connection(){
    const n=Object.keys(drafts).length;
    $('conexion').textContent=(navigator.onLine?'En línea':'Sin conexión')+(n?' · '+n+' borradores locales':'');
}
function settings(){
    $('toma').classList.toggle('oscuro',read('.dark',false));
    $('sonido').textContent=read('.sound',false)?'Sonido ✓':'Silencio';
}
$('tema').onclick=()=>{persist('.dark',!read('.dark',false));settings()};
$('sonido').onclick=()=>{persist('.sound',!read('.sound',false));settings()};
document.addEventListener('click',()=>{
    if(window.AudioContext && read('.sound',false)) audio ??= new AudioContext();
},true);
window.addEventListener('offline',connection);
window.addEventListener('online',()=>{connection();notice('Conexión recuperada. Revisa los borradores antes de enviarlos.')});
function index(p){
    p.words=[p.producto_nombre,p.producto_sku,p.categoria,p.marca].map(normal).join(' ');
    p.code=normal(p.producto_sku);
    return p;
}
function populate(list){
    rows=list.map(index);
    for(const k of ['categoria','marca']){
        const select=$(k), old=select.value;
        select.length=1;
        [...new Set(rows.map(p=>p[k]).filter(Boolean))].sort().forEach(v=>select.add(new Option(v,v)));
        if([...select.options].some(o=>o.value===old)) select.value=old;
    }
}
function stats(){
    const counted=rows.filter(p=>!pending(p)), stock=rows.filter(p=>+p.stock_sistema>0);
    const checked=stock.filter(p=>!pending(p)).length;
    const pct=stock.length?Math.round(100*checked/stock.length):0;
    $('indicadores').innerHTML=[[counted.length,'Contados',3],[rows.length-counted.length,'Pendientes',1],
        [rows.filter(p=>pending(p)&&balance(p)!==0).length,'Pendientes con saldo',2],
        [counted.filter(p=>diff(p)).length,'Diferencias',4]].map(([n,label,f])=>
        `<button data-filter="${f}"><strong>${n}</strong>${label}</button>`).join('');
    $('avance').innerHTML=`<progress max="100" value="${pct}"></progress>${checked} de ${stock.length} con saldo positivo de referencia · ${pct}% · ${rows.length} en catálogo · ${counted.filter(p=>!+p.stock_sistema && +p.conteo_fisico).length} encontrados con saldo cero`;
    $('recientes').innerHTML=counted.sort((a,b)=>String(b.fecha_conteo).localeCompare(String(a.fecha_conteo))).slice(0,10)
        .map(p=>`<button class="reciente" data-go="${p.id}">${title(p)}<br><small>${+p.conteo_fisico} ${escape(p.unidad_nombre)} · ${escape(p.fecha_conteo)}</small></button>`).join('') || 'Aún sin conteos';
    $('historial').innerHTML=history.slice(0,100).map(h=>`<div class="linea">${escape(h.replace(/^#\d+ /,''))}</div>`).join('');
    if($('deshacer')) $('deshacer').disabled=!undo;
    connection();
}
function rate(){
    const n=history.filter(h=>h.startsWith('#'+start+' ')).length;
    const seconds=Math.floor((Date.now()-start)/1000);
    $('ritmo').textContent=ctx.cerrada?'Informe de cierre':`Sesión · ${Math.floor(seconds/60)} min · ${n} registros · ${Math.round(n*3600/Math.max(60,seconds))}/h`;
}
function matches(p,f){
    const x=pending(p),d=diff(p);
    return [true,x,x&&balance(p)!==0,!x,!x&&d,!x&&d<0,!x&&d>0,!x&&!d,!!drafts[p.id],x&&balance(p)===0][f];
}
function filter(){
    const query=$('buscar').value.trim(), words=query.split(/\s+/).map(normal);
    const f=+$('filtro').value;
    const candidates=rows.filter(p=>{
        if(['categoria','marca'].some(k=>$(k).value && $(k).value!==p[k])) return false;
        if(!words.every(w=>p.words.includes(w)) && !p.code.includes(normal(query))) return false;
        return true;
    });
    results=candidates.filter(p=>matches(p,f));
    const resultsForTab=id=>candidates.filter(p=>matches(p,id)).length;
    const code=normal(query), rank=p=>code&&code===p.code?0:code&&normal(p.producto_nombre).startsWith(code)?1:2;
    results.sort((a,b)=>rank(a)-rank(b)||($('orden').selectedIndex===1?Math.abs(impact(b))-Math.abs(impact(a)):
        $('orden').selectedIndex===2?String(b.fecha_conteo||'').localeCompare(String(a.fecha_conteo||'')):0)
        ||a.producto_nombre.localeCompare(b.producto_nombre,'es'));
    selected=Math.max(0,Math.min(selected,results.length-1));
    const label=id=>$('filtro').options[id].text;
    if($('vistas')){
        const tabs=[1,2,9,3,0];
        if(Object.keys(drafts).length || f===8)tabs.push(8);
        $('vistas').innerHTML=tabs.map(id=>{
            const total=rows.filter(p=>matches(p,id)).length;
            const count=query||$('marca').value||$('categoria').value
                ? resultsForTab(id)+' de '+total : total;
            return `<button data-filter="${id}" aria-pressed="${id===f}">${label(id)}<b>${count}</b></button>`;
        }).join('');
    }
    $('indicadores').querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',+b.dataset.filter===f));
    $('tituloLista').textContent=label(f)+' · '+results.length+(query?' para “'+query+'”':'');
    $('buscar').placeholder='Buscar en '+label(f).toLowerCase()+' · F2';
    page=Math.floor(selected/limit);
    render();
}
function card(p,i){
    const x=pending(p),d=diff(p), draft=drafts[p.id];
    const label=x?(ctx.cerrada?'No encontrado':'Pendiente'):(d>0?'Sobrante +'+d:d<0?'Faltante '+d:'Correcto');
    const input=`<div class="acciones">
      <button data-inc="-1" aria-label="Restar uno">−</button>
      <input inputmode="decimal" aria-label="Cantidad de ${title(p)}" autocomplete="off" placeholder="Cant." value="${escape(draft?.value)}">
      <button data-inc="1" aria-label="Sumar uno">+</button>
      <button class="verde" data-save="${x?'reemplazar':'sumar'}">${x?'Confirmar':'Sumar'}</button>
      ${x?'':'<button data-save="reemplazar">Reemplazar</button>'}
      <button data-calc aria-label="Calculadora de cajas">🧮</button>
    </div><div class="atajos"></div>`;
    return `<article id="row-${p.id}" data-id="${p.id}" class="fila ${i===selected?'elegida':''} ${x?'':d<0?'menos':d>0?'mas':'igual'}">
    <div class="datos"><b>${title(p)}</b>
      <small>${escape(p.producto_sku||'Sin SKU')} · ${escape(p.unidad_nombre)} · ${escape(p.marca)} ${escape(p.categoria)}</small>
      <span class="estado">${label}</span> ${x?'':' · Físico <b style="display:inline">'+(+p.conteo_fisico)+'</b>'}
      <small>Sistema ${+p.stock_sistema} ${!ctx.cerrada && +p.actual!==+p.stock_sistema?' · Último saldo '+(+p.actual):''} · Impacto estimado ${money(impact(p))}</small>
      ${draft?'<span class="error">Borrador local · '+escape(draft.mode)+' · '+escape(draft.area)+'</span> <button data-drop>Descartar</button>':''}
    </div>${ctx.cerrada?'':input}</article>`;
}
function render(print=false){
    const offset=print?0:page*limit;
    $('paginacion').innerHTML=`${results.length} resultados · Página ${page+1} de ${Math.max(1,Math.ceil(results.length/limit))}
        <button data-page="-1" ${!page?'disabled':''}>‹</button><button data-page="1" ${offset+limit>=results.length?'disabled':''}>›</button>`;
    if(!print && mode() && mode()!=='Normal'){
        $('paginacion').innerHTML=`<button data-step="-1" ${selected?'':'disabled'}>‹ Anterior</button>
          ${results.length?selected+1:0} de ${results.length}
          <button data-step="1" ${selected+1<results.length?'':'disabled'}>Siguiente ›</button>
          <button data-undo ${undo?'':'disabled'}>↶ Deshacer</button>`;
    }
    const empty=$('filtro').value==='1' && !rows.some(pending)
        ? 'Todos los productos fueron contados.'
        : 'Sin coincidencias en esta lista. Selecciona Todos para buscar también en los demás estados.';
    $('lista').innerHTML=results.slice(offset,print?undefined:offset+limit).map((p,i)=>card(p,i+offset)).join('')||empty;
}
function reset(f=$('filtro').value){
    $('categoria').value=$('marca').value=$('buscar').value='';
    $('filtro').value=f; selected=0; filter();
}
function focusRow(){
    const p=results[selected]; if(!p)return;
    const row=$('row-'+p.id);
    row.scrollIntoView({block:'nearest'});
    row.querySelector('input')?.select();
}
function go(id){
    const p=rows.find(p=>p.id==id);
    if(!p)return;
    reset(pending(p)?1:3); selected=results.indexOf(p); filter(); focusRow();
}
function number(expr){
    const str=expr.replace(/,/g,'.').replace(/\s*[×x]\s*/gi,'*').trim();
    if(str.length>80 || !/^\d+(?:\.\d{1,2})?(?:[+*-]\d+(?:\.\d{1,2})?)*$/.test(str))return NaN;
    const n=str.match(/[+-]?[^+-]+/g).reduce((sum,term)=>sum+term.split('*').reduce((a,b)=>a*Number(b),1),0);
    return n>=0 && n<1e8 && Math.abs(n-round(n))<1e-7?round(n):NaN;
}
async function api(route,body){
    const response=await fetch(ctx.url+route,{method:'POST',body});
    const data=await response.json();
    if(!data.ok) throw new Error(data.error||'No se pudo guardar.');
    return data;
}
function form(fields={}){
    const fd=new FormData();
    Object.entries({toma_id:ctx.id,...fields}).forEach(([k,v])=>fd.set(k,v));
    return fd;
}
async function run(fn){
    if(busy)return;
    busy=true; $('toma').inert=true;
    try{await fn()}
    catch(e){notice(e instanceof SyntaxError || e instanceof TypeError?'Sin confirmación. Recarga y comprueba el conteo antes de repetir.':e.message,true)}
    finally{busy=false;$('toma').inert=false;connection()}
}
function remember(p,value,mode){
    if(value==='')delete drafts[p.id];
    else drafts[p.id]={value,mode,area:drafts[p.id]?.area??area(),version:drafts[p.id]?.version||p.version};
    persist('.drafts',drafts);connection();
}
async function save(p,operation,input){
    if(busy)return;
    const isUndo=operation==='deshacer';
    const quantity=isUndo?0:number(input.value);
    if(!Number.isFinite(quantity))return notice('Usa cantidades positivas o cero y hasta dos decimales.',true);
    if(drafts[p.id] && drafts[p.id].version!==p.version)
        return notice('El servidor tiene otro conteo. Verifica el total y descarta el borrador antes de volver a ingresar.',true);
    if(!isUndo){
        if(!pending(p) && !confirm(`${p.producto_nombre} · ${operation} ${quantity}. Total físico propuesto ${operation==='sumar'?round(+p.conteo_fisico+quantity):quantity}. ¿Guardar?`))return;
        remember(p,input.value,operation);
        if(!navigator.onLine){
            if(!persist('.drafts',drafts))return;
            notice('Borrador local. Verifica el saldo y confirma al recuperar conexión.',true);reset();$('buscar').focus();return
        }
    }
    let success=false;
    await run(async()=>{
        const data=await api('guardar-detalle',JSON.stringify({toma_id:ctx.id,id:p.id,version:p.version,conteo:quantity,modo:operation}));
        Object.assign(p,index(data.fila));
        undo=isUndo?null:p;
        history.unshift(`#${start} ${new Date().toLocaleTimeString()} · ${drafts[p.id]?.area||area()} · ${p.producto_nombre} · ${operation} ${isUndo?'':quantity} → ${pending(p)?'pendiente':+p.conteo_fisico}`);
        persist('.history',history);
        remember(p,''); stats();rate();
        if($('buscar').value)selected=0;
        $('buscar').value='';filter();success=true;
        notice(p.producto_nombre+' · '+(pending(p)?'Pendiente':+p.conteo_fisico+' guardado'));
        if(read('.sound',false))navigator.vibrate?.(40);
    });
    if(success)$('buscar').focus();
}
function shortcuts(input){
    const row=input.closest('article'),p=rows.find(r=>r.id==row.dataset.id),n=number(input.value);
    row.querySelector('.atajos').innerHTML=[5,10,12].map(q=>`<button data-inc="${q}">+${q}</button>`).join('')+
        (Number.isFinite(n)?(pending(p)?' Total '+n:' Al sumar → '+round(+p.conteo_fisico+n)):' Ej. 8*12+5');
}
$('lista').onfocusin=e=>{if(e.target.matches('input'))shortcuts(e.target)};
$('lista').oninput=e=>{
    const p=rows.find(r=>r.id==e.target.closest('article').dataset.id);
    remember(p,e.target.value,pending(p)?'reemplazar':'sumar');shortcuts(e.target);
};
$('lista').onclick=e=>{
    const b=e.target.closest('button'),row=b?.closest('article');if(!row)return;
    const p=rows.find(r=>r.id==row.dataset.id),input=row.querySelector('input');
    if(b.dataset.save)save(p,b.dataset.save,input);
    if(b.hasAttribute('data-drop') && confirm('¿Descartar este borrador local?')){remember(p,'');filter()}
    if(b.dataset.inc){
        const n=number(input.value||'0');
        if(!Number.isFinite(n))return notice('Corrige la cantidad.',true);
        input.value=Math.max(0,round(n+Number(b.dataset.inc)));input.dispatchEvent(new Event('input',{bubbles:true}));
    }
    if(b.hasAttribute('data-calc')){
        dialog.innerHTML=`<h2>${title(p)}</h2><form method="dialog">
        <label class="linea">Cajas<input type="number" min="0" value="1" required></label>
        <label class="linea">Unidades por caja<input type="number" min="1" required></label>
        <label class="linea">Sueltas<input type="number" min="0" step=".01" value="0" required></label>
        <output class="linea"></output><button class="verde">Aplicar</button> <button type="button" id="cancelar">Cancelar</button></form>`;
        const calc=dialog.querySelector('form'),[a,b,c]=calc.querySelectorAll('input');
        calc.oninput=()=>calc.querySelector('output').value=round(a.value*b.value+Number(c.value));
        calc.onsubmit=()=>{input.value=calc.querySelector('output').value;input.dispatchEvent(new Event('input',{bubbles:true}))};
        $('cancelar').onclick=()=>dialog.close();dialog.showModal();
    }
};
$('lista').onkeydown=e=>{
    if(e.key==='Enter' && e.target.matches('input')){
        e.preventDefault();
        const row=e.target.closest('article');
        const action=drafts[row.dataset.id]?.mode;
        (row.querySelector('[data-save="'+action+'"]')||row.querySelector('[data-save]')).click();
    }
};
$('buscar').oninput=()=>{selected=0;filter()};
if($('vistas'))$('vistas').onclick=e=>{
    const b=e.target.closest('button');
    if(!b)return;
    $('filtro').value=b.dataset.filter;
    selected=0;filter();
};
$('buscar').onkeydown=e=>{
    if(e.key==='Enter'){
        e.preventDefault();
        if(!results.length)return notice('No hay coincidencias.',true);
        if(mode()==='Escáner' && (!normal(e.target.value)||results[selected].code!==normal(e.target.value)))
            return notice('El SKU no coincide. Revisa el código.',true);
        if(!pending(results[selected]))notice('Ya contado. Enter suma a la cantidad anterior.');
        focusRow();
    }
    if(['ArrowDown','ArrowUp'].includes(e.key)){
        e.preventDefault();selected=Math.max(0,Math.min(results.length-1,selected+(e.key==='ArrowDown'?1:-1)));
        filter();$('row-'+results[selected]?.id)?.scrollIntoView({block:'nearest'});
    }
};
for(const id of ['filtro','marca','categoria','orden'])$(id).onchange=()=>{selected=0;filter()};
$('limpiar').onclick=()=>reset(ctx.cerrada?0:1);
$('indicadores').onclick=e=>{const b=e.target.closest('button');if(b)reset(b.dataset.filter)};
$('paginacion').onclick=e=>{
    const b=e.target;
    if(b.hasAttribute('data-undo'))return $('deshacer').click();
    if(b.dataset.page)selected=(page+Number(b.dataset.page))*limit;
    if(b.dataset.step)selected+=Number(b.dataset.step);
    filter();$('buscar').focus();
};
$('recientes').onclick=e=>{const b=e.target.closest('button');if(b)go(b.dataset.go)};
document.addEventListener('keydown',e=>{
    if(dialog.open||document.querySelector('.modal.show')||busy)return;
    const action={F2:()=>$('buscar').select(),F4:()=>$('nuevo')?.click(),F6:()=>reset(4),Escape:()=>{reset();$('buscar').focus()}}[e.key];
    if(action){e.preventDefault();action()}
    if(e.ctrlKey && e.key==='z' && !e.target.matches('input,textarea'))$('deshacer')?.click();
});
function showZones(){
    persist('.zones',zones);
    $('areas').innerHTML=zones.map((z,i)=>`<div class="linea"><label><input type="radio" name="active" value="${i}" ${z.active?'checked':''}> ${escape(z.name)}</label>
      <label><input type="checkbox" value="${i}" ${z.done?'checked':''}> Lista</label></div>`).join('')+
      `<small>${zones.filter(z=>z.done).length} de ${zones.length} zonas revisadas</small>`;
}
if(!ctx.cerrada){
    showZones();
    $('actualizar').onclick=()=>run(async()=>{
        const data=await api('revisar',form());
        populate(data.filas);
        if(undo)undo=rows.find(p=>p.version===undo.version) || null;
        stats();filter();notice('Saldos y conteos actualizados.');
    });
    $('zonas').onsubmit=e=>{
        e.preventDefault();const name=$('zona').value.trim();
        if(!name||zones.some(z=>z.name===name))return;
        zones.forEach(z=>z.active=false); zones.push({name,active:true,done:false});$('zona').value='';showZones();
    };
    $('areas').onchange=e=>{
        if(e.target.type==='radio')zones.forEach((z,i)=>z.active=i==e.target.value);
        else zones[e.target.value].done=e.target.checked;
        showZones();
    };
    $('deshacer').onclick=()=>{if(undo && !drafts[undo.id] && confirm('¿Deshacer el último cambio en '+undo.producto_nombre+'?'))save(undo,'deshacer')};
    $('form-nuevo-producto').onsubmit=async function(e){
        e.preventDefault();let id;
        await run(async()=>{
            const data=await api('crear-producto-rapido',new FormData(this));
            document.querySelector('#modalNuevoProducto .btn-close').click();
            this.reset();id=data.detalle_id;
            const updated=await api('revisar',form());
            populate(updated.filas);stats();
        });
        if(id)go(id);
    };
    $('modo').onchange=()=>{reset();$('buscar').focus();$('toma').classList.toggle('rapido',mode()!=='Normal')};
}
function summary(){
    const missing=rows.filter(p=>pending(p)&&balance(p)!==0);
    const total=list=>list.reduce((sum,p)=>sum+impact(p),0);
    const counted=rows.filter(p=>!pending(p));
    const lines=[
        ['Faltantes contados',money(total(counted.filter(p=>diff(p)<0)))],
        ['Sobrantes contados',money(total(counted.filter(p=>diff(p)>0)))],
        ['No encontrados con saldo ('+missing.length+')',money(total(missing))],
        ['Ajuste neto estimado',money(total(rows))],
        ['Diferencias sin costo',rows.filter(p=>diff(p)&&!+p.costo).length],
        ['Cambios con vencimiento',rows.filter(p=>diff(p)&&+p.maneja_vencimiento).length]
    ];
    return lines.map(([k,v])=>`<div class="linea">${k}<strong>${v}</strong></div>`).join('')+
        '<small>Estimado con el precio de compra actual. El ajuste afecta el saldo general, sin distribuirlo entre lotes.</small>';
}
if(!ctx.cerrada)$('revisar').onclick=async()=>{
    if(Object.keys(drafts).length){reset(8);return notice('Confirma o descarta los borradores de este dispositivo.',true)}
    let revision;
    await run(async()=>{
        revision=await api('revisar',form());
        populate(revision.filas);stats();reset(2);$('orden').selectedIndex=1;filter();
    });
    if(!revision)return;
    const count=rows.filter(p=>pending(p)).length;
    dialog.innerHTML=`<h2>Revisión de la toma #${ctx.id}</h2>${summary()}
        <p class="error">${count} pendientes quedarán en cero. Zonas locales pendientes de revisar · ${zones.filter(z=>!z.done).length}</p>
        <label><input id="confirmar" type="checkbox"> Revisé la sucursal y confirmé que todos los dispositivos terminaron de enviar sus conteos.</label>
        <div class="linea"><button id="volver">Ver no encontrados</button><button disabled id="cerrar" class="peligro">${count?'Poner pendientes en cero y cerrar':'Cerrar y ajustar'}</button></div>`;
    $('volver').onclick=()=>dialog.close();
    $('confirmar').onchange=e=>$('cerrar').disabled=!e.target.checked;
    $('cerrar').onclick=()=>{
        dialog.close();
        if(Object.keys(read('.drafts',{})).length)return notice('Hay borradores. Recarga para revisarlos.',true);
        run(async()=>{await api('finalizar',form({firma:revision.firma}));location.reload()});
    };
    dialog.showModal();
};
$('exportar').onclick=()=>{
    const cell=v=>'"'+String(v??'').replace(/"/g,'""').replace(/^[=+@-]/,m=>typeof v==='number'?m:"'"+m)+'"';
    const lines=[['SKU','Producto','Marca','Categoría','Estado','Referencia','Físico','Diferencia prevista','Impacto estimado Q','Fecha'],
        ...results.map(p=>[p.producto_sku,p.producto_nombre,p.marca,p.categoria,pending(p)?(ctx.cerrada?'No encontrado':'Pendiente'):'Contado',
            pending(p)?balance(p):+p.stock_sistema,pending(p)&&!ctx.cerrada?'':+p.conteo_fisico,diff(p),round(impact(p)),p.fecha_conteo])];
    const link=document.createElement('a');
    link.href=URL.createObjectURL(new Blob(['\ufeff'+lines.map(l=>l.map(cell).join(';')).join('\r\n')],{type:'text/csv;charset=utf-8'}));
    link.download='toma-'+ctx.id+'.csv';link.click();setTimeout(()=>URL.revokeObjectURL(link.href),1000);
};
$('imprimir').onclick=()=>{
    const fast=$('toma').classList.contains('rapido');
    $('toma').classList.remove('rapido');render(true);window.print();
    $('toma').classList.toggle('rapido',fast);render();
};
if('BarcodeDetector' in window && navigator.mediaDevices && !ctx.cerrada){
    $('camara').hidden=false;
    $('camara').onclick=async()=>{
        let stream;
        try{
            const detector=new BarcodeDetector();
            stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}});
            dialog.innerHTML='<video playsinline muted></video><button id="salirCamara">Cancelar</button>';
            $('salirCamara').onclick=()=>dialog.close();dialog.showModal();
            const video=dialog.querySelector('video');video.srcObject=stream;await video.play();
            while(dialog.open && video.isConnected){
                const [hit]=await detector.detect(video);
                if(hit && dialog.open){
                    dialog.close();reset(0);$('modo').value='Escáner';$('buscar').value=hit.rawValue;filter();
                    $('buscar').dispatchEvent(new KeyboardEvent('keydown',{key:'Enter'}));break;
                }
                await new Promise(resolve=>setTimeout(resolve,180));
            }
        }catch{dialog.close();notice('Cámara no disponible. Escribe el SKU o usa el lector USB.',true)}
        finally{stream?.getTracks().forEach(t=>t.stop())}
    };
}
settings();populate(ctx.filas);stats();rate();setInterval(rate,30000);
if(ctx.cerrada){
    $('avance').insertAdjacentHTML('afterend','<details open><summary>Informe de cierre</summary>'+summary()+'</details>');
    reset(0);
}else{
    reset(1);
    if(Object.keys(drafts).length)notice('Hay borradores locales pendientes de verificar.',true);
}
})(sesionToma);
