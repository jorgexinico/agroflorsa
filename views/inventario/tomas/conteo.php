<?php
$base = $_ENV['APP_NAME'] ? '/' . $_ENV['APP_NAME'] : '';
$cerrada = $toma->estado !== 'en_progreso';
?>
<style><?php require __DIR__.'/conteo.css'; ?></style>
<main id="toma">
<header>
 <a href="<?= s($base) ?>/inventario/tomas">← Salir</a>
 <div><small>INVENTARIO · #<?= $toma->id ?></small><h1><?= s($sucursal->nombre) ?></h1></div>
 <span id="conexion" role="status"></span>
 <button id="sonido" aria-label="Sonidos"></button>
 <button id="tema" aria-label="Cambiar tema">◐</button>
 <?php if (!$cerrada): ?><button class="verde" id="revisar">Revisar cierre</button><?php endif; ?>
</header>
<section id="indicadores"></section>
<div id="avance"></div>
<?php if (!$cerrada): ?>
<nav id="vistas" aria-label="Listas de conteo"></nav>
<?php endif; ?>
<div class="barra">
 <input id="buscar" type="search" placeholder="Buscar nombre, marca o SKU · F2" aria-label="Buscar producto" autocomplete="off">
 <button id="camara" hidden>Cámara</button>
 <?php if (!$cerrada): ?>
 <button id="nuevo" data-bs-toggle="modal" data-bs-target="#modalNuevoProducto">+ Nuevo</button>
 <select id="modo" aria-label="Modo de captura"><option>Normal</option><option>Rápido</option><option>Escáner</option></select>
 <?php endif; ?>
</div>
<div class="filtros">
 <select id="filtro" aria-label="Estado">
 <?php foreach (['Todos','Pendientes','Pendientes con saldo','Contados','Diferencias','Faltantes','Sobrantes','Sin diferencias','Borradores','Pendientes en cero'] as $i=>$f): ?>
 <option value="<?= $i ?>"><?= $f ?></option>
 <?php endforeach; ?>
 </select>
 <select id="categoria" aria-label="Categoría"><option value="">Categorías</option></select>
 <select id="marca" aria-label="Marca"><option value="">Marcas</option></select>
 <select id="orden" aria-label="Orden"><option>Nombre</option><option>Mayor impacto</option><option>Recientes</option></select>
 <button id="limpiar">Limpiar</button>
 <?php if (!$cerrada): ?><button id="actualizar">Actualizar saldos</button><?php endif; ?>
 <button id="exportar">CSV</button>
 <button id="imprimir">Imprimir / PDF</button>
</div>
<div id="aviso" role="status"></div>
<div class="columnas">
 <section><h2 id="tituloLista" aria-live="polite"></h2><div id="paginacion"></div><div id="lista"></div></section>
 <aside>
 <?php if (!$cerrada): ?>
 <details open><summary>Zonas de este dispositivo</summary>
 <form id="zonas"><input id="zona" maxlength="50" placeholder="Ej. Bodega" required><button>+</button></form>
 <div id="areas"></div></details>
 <button id="deshacer" disabled>↶ Deshacer último</button>
 <?php endif; ?>
 <h2>Últimos conteos</h2><div id="recientes"></div>
 <details><summary>Historial local · últimos 100</summary><div id="historial"></div></details>
 <small id="ritmo"></small>
 </aside>
</div>
<dialog id="dialogo"></dialog>
</main>
<div class="modal fade" id="modalNuevoProducto" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form id="form-nuevo-producto" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Añadir Producto (Completo)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-8 mb-3">
                        <label class="form-label">Nombre del Producto *</label>
                        <input type="text" name="nombre" class="form-control" required>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">SKU (Vacío = Auto)</label>
                        <input type="text" name="sku" class="form-control" placeholder="Generado automático">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Precio Compra</label>
                        <div class="input-group">
                            <span class="input-group-text">Q</span>
                            <input type="number" step="0.01" name="precio_compra" class="form-control" value="0">
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Precio Venta (Público)</label>
                        <div class="input-group">
                            <span class="input-group-text">Q</span>
                            <input type="number" step="0.01" name="precio_publico" class="form-control" value="0">
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Precio Mayorista</label>
                        <div class="input-group">
                            <span class="input-group-text">Q</span>
                            <input type="number" step="0.01" name="precio_mayorista" class="form-control" value="0">
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Marca</label>
                        <select name="marca_id" class="form-select">
                            <option value="">-- Seleccionar --</option>
                            <?php foreach($marcas as $m): ?>
                                <option value="<?= $m->id ?>"><?= s($m->nombre) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Categoría</label>
                        <select name="categoria_id" class="form-select">
                            <option value="">-- Seleccionar --</option>
                            <?php foreach($categorias as $c): ?>
                                <option value="<?= $c->id ?>"><?= s($c->nombre) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Unidad (Presentación) *</label>
                        <select name="unidad_id" class="form-select" required>
                            <option value="">-- Seleccionar --</option>
                            <?php foreach($unidades as $u): ?>
                                <option value="<?= $u->id ?>"><?= s($u->nombre) ?> (<?= s($u->abreviatura) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row align-items-center">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Tipo de Producto</label>
                        <select name="tipo" class="form-select">
                            <option value="mercaderia">Mercadería para la Venta</option>
                            <option value="materia_prima">Materia Prima</option>
                            <option value="terminado">Producto Terminado (Producción)</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3 mt-md-4">
                        <div class="form-check form-switch fs-5">
                            <input class="form-check-input" type="checkbox" role="switch" name="maneja_vencimiento" id="flexSwitchCheckChecked">
                            <label class="form-check-label ms-2" for="flexSwitchCheckChecked">¿Maneja Fecha de Vencimiento?</label>
                        </div>
                    </div>
                </div>

                <input type="hidden" name="toma_id" value="<?= $toma->id ?>">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary" id="btn-guardar-prod">Guardar y Añadir a Conteo</button>
            </div>
        </form>
    </div>
</div>

<script>
const sesionToma = <?= json_encode([
    'id'=>$toma->id, 'usuario'=>$_SESSION['usuario_id'], 'cerrada'=>$cerrada,
    'url'=>$base.'/inventario/tomas/', 'filas'=>$detalles
], JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
<?php require __DIR__.'/conteo.js'; ?>
const modalInputNombre = document.querySelector('#modalNuevoProducto input[name="nombre"]');
const modalInputSKU = document.querySelector('#modalNuevoProducto input[name="sku"]');
const modalSelectMarca = document.querySelector('#modalNuevoProducto select[name="marca_id"]');
const modalSelectCat = document.querySelector('#modalNuevoProducto select[name="categoria_id"]');
const modalSelectUnidad = document.querySelector('#modalNuevoProducto select[name="unidad_id"]');

function autoGenerarSkuModal() {
    if(!modalInputNombre.value) {
        modalInputSKU.value = '';
        return;
    }
    
    let marcaStr = 'GENE';
    if(modalSelectMarca.selectedIndex > 0) {
        let txt = modalSelectMarca.options[modalSelectMarca.selectedIndex].text.replace(/[^A-Za-z0-9]/g, '');
        if(txt) {
            marcaStr = txt.substring(0,4).toUpperCase();
            if(marcaStr.length < 4) marcaStr = marcaStr.padEnd(4, 'X');
        }
    }

    let catStr = 'XXXX';
    if(modalSelectCat.selectedIndex > 0) {
        let txt = modalSelectCat.options[modalSelectCat.selectedIndex].text.replace(/[^A-Za-z0-9]/g, '');
        if(txt) {
            catStr = txt.substring(0,4).toUpperCase();
            if(catStr.length < 4) catStr = catStr.padEnd(4, 'X');
        }
    }

    let nombreStr = 'XXXX';
    let nombreLimpio = modalInputNombre.value.replace(/[^A-Za-z0-9]/g, '');
    if (nombreLimpio.length > 0) {
        nombreStr = nombreLimpio.substring(0, 4).toUpperCase();
        if (nombreStr.length < 4) nombreStr = nombreStr.padEnd(4, 'X');
    }

    let unidadStr = 'UND';
    if(modalSelectUnidad.selectedIndex > 0) {
        let txt = modalSelectUnidad.options[modalSelectUnidad.selectedIndex].text;
        // Extraer lo que está entre paréntesis (Abreviatura)
        let match = txt.match(/\((.*?)\)/);
        if(match) unidadStr = match[1].toUpperCase();
    }

    modalInputSKU.value = `${marcaStr}-${catStr}-${nombreStr}-${unidadStr}`;
}

[modalInputNombre, modalSelectMarca, modalSelectCat, modalSelectUnidad].forEach(el => {
    el.addEventListener('input', autoGenerarSkuModal);
    el.addEventListener('change', autoGenerarSkuModal);
});

</script>
