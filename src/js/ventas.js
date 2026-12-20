/**
 * ventas.js — Lógica de la vista Nueva Venta
 * Tabla dinámica de productos: agregar filas, recalcular subtotal y total.
 */

document.addEventListener('DOMContentLoaded', () => {

    // ── Tabla dinámica de productos ───────────────────────
    const tbody = document.getElementById('venta-items');
    const btnAdd = document.getElementById('btn-add-item');

    if (!tbody || !btnAdd) return;

    btnAdd.addEventListener('click', () => addRowVenta(tbody));
    configurarRecepcionRapida(tbody);

    // ── Buscador de productos con datalist ───────────────
    const searchInput = document.getElementById('buscar-producto-venta');
    const dataList = document.getElementById('lista-productos-venta');
    
    if (searchInput && dataList) {
        // Evitar que al escanear o presionar Enter se envíe el formulario
        searchInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                procesarBusqueda(e);
            }
        });

        function procesarBusqueda(e) {
            const val = e.target.value.trim().toLowerCase();
            if (!val) return;
            const options = dataList.options;
            
            for (let i = 0; i < options.length; i++) {
                const optValue = options[i].value.trim().toLowerCase();
                const optSku = (options[i].dataset.sku || options[i].getAttribute('data-sku') || '').trim().toLowerCase();
                
                // Buscar por opción exacta o por SKU
                if (optValue === val || (optSku !== '' && optSku === val)) {
                    const id = options[i].dataset.id || options[i].getAttribute('data-id');
                    if (id) {
                        e.target.value = ''; // Limpiar buscador
                        addRowVenta(tbody, id);
                        // Desenfoque y reenfoque rápido para limpiar estado del datalist y navegadores móviles
                        searchInput.blur();
                        setTimeout(() => searchInput.focus(), 50);
                    }
                    break;
                }
            }
        }

        searchInput.addEventListener('input', procesarBusqueda);
        searchInput.addEventListener('change', procesarBusqueda);
    }

    tbody.addEventListener('click', (e) => {
        if (e.target.closest('.btn-remove-row')) {
            e.target.closest('.venta-item-row').remove();
            validateStockRows(tbody);
            recalcTotalVenta();
        }
        
        // Manejar botones + y - para móviles
        if (e.target.closest('.btn-plus') || e.target.closest('.btn-minus')) {
            const row = e.target.closest('.venta-item-row');
            const input = row.querySelector('.venta-cantidad');
            let val = parseFloat(input.value) || 0;
            if (e.target.closest('.btn-plus')) {
                input.value = val + 1;
            } else if (e.target.closest('.btn-minus') && val > 1) {
                input.value = val - 1;
            }
            // Disparar input event para que recalcule
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });

    tbody.addEventListener('input', (e) => {
        if (e.target.matches('.venta-cantidad, .venta-precio, .venta-abrir-envase')) {
            const row = e.target.closest('.venta-item-row');
            validateStockRows(tbody);
            recalcRowVenta(row);
            recalcTotalVenta();
        }
    });

    const carritoEnviado = document.getElementById('carrito-venta-enviado');
    const cartItems = carritoEnviado
        ? JSON.parse(carritoEnviado.textContent)
        : JSON.parse(localStorage.getItem('agro_cart') || '[]');
    const btnClearLocal = document.getElementById('btn-clear-cart-local');

    for (const item of cartItems) {
        const row = addRowVenta(tbody, item.id, !carritoEnviado);
        if (!carritoEnviado || !row) continue;
        const select = row.querySelector('.venta-select');
        if (item.id && select.value !== String(item.id)) {
            select.add(new Option(item.nombre, item.id, true, true));
            select.dispatchEvent(new Event('change'));
        }
        row.querySelector('.venta-cantidad').value = item.cantidad;
        row.querySelector('.venta-precio').value = item.precio;
        const abrir = row.querySelector('.venta-abrir-envase');
        abrir.checked = item.abrir && !abrir.disabled;
        if (item.errores.length) {
            row.classList.add('border-danger');
            const alerta = row.querySelector('.venta-error-fila');
            alerta.textContent = item.nombre + ': ' + item.errores.join(' ');
            alerta.hidden = false;
        }
        recalcRowVenta(row);
    }
    if (cartItems.length) {
        validateStockRows(tbody);
        recalcTotalVenta();
        btnClearLocal?.classList.remove('d-none');
        btnClearLocal?.addEventListener('click', () => {
            localStorage.removeItem('agro_cart');
            window.location.assign(window.location.pathname);
        });
    }

    // ── Ocultar/mostrar método de pago ────────────────────
    const tipoPago = document.getElementById('tipo-pago');
    const metodoPagoWrap = document.getElementById('metodo-pago-wrap');
    tipoPago?.addEventListener('change', function () {
        if (metodoPagoWrap) {
            metodoPagoWrap.style.display = this.value === 'contado' ? '' : 'none';
        }
    });

    tipoPago?.dispatchEvent(new Event('change'));

    // Cambiar tipo de precio en masa
    const tipoPrecioSelector = document.getElementById('tipo-precio');
    if (tipoPrecioSelector && tbody) {
        tipoPrecioSelector.addEventListener('change', () => {
            const currentTipo = tipoPrecioSelector.value;
            const selects = tbody.querySelectorAll('.venta-select');
            
            selects.forEach(sel => {
                const row = sel.closest('.venta-item-row');
                const opt = sel.selectedOptions[0];
                if (opt) {
                    const precio = currentTipo === 'mayorista' 
                                   ? (opt.dataset.precioMayorista || 0) 
                                   : (opt.dataset.precioPublico || 0);
                    row.querySelector('.venta-precio').value = precio;
                    recalcRowVenta(row);
                }
            });
            recalcTotalVenta();
        });
    }
});

function configurarRecepcionRapida(tbody) {
    const dialogo = document.getElementById('recepcion-rapida');
    const form = document.getElementById('form-recepcion-rapida');
    if (!dialogo || !form) return;
    const selector = form.elements.producto_id;
    const guardar = form.querySelector('button[type="submit"]');
    const cerrar = document.getElementById('btn-cancelar-recepcion');
    const error = document.getElementById('recepcion-error');

    document.getElementById('btn-recepcion-rapida').addEventListener('click', () => dialogo.showModal());
    cerrar.addEventListener('click', () => dialogo.close());
    dialogo.addEventListener('cancel', event => {
        if (guardar.disabled) event.preventDefault();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (guardar.disabled) return;
        const producto = selector.selectedOptions[0];
        const datos = new FormData(form);
        guardar.disabled = true;
        cerrar.disabled = true;
        error.textContent = '';
        try {
            const response = await fetch(form.action, { method: 'POST', body: datos });
            const resultado = await response.json();
            if (!response.ok || !resultado.ok) {
                error.textContent = resultado.error || 'No se pudo registrar la entrada.';
                return;
            }

            actualizarProductoRecibido(tbody, producto, resultado.stock);
            document.getElementById('recepcion-venta-aviso').textContent =
                'Entrada #' + resultado.recepcion + ' registrada. Existencia: ' + resultado.stock + '. Pendiente de factura.';
            form.reset();
            form.elements.clave.value = resultado.clave;
            dialogo.close();
        } catch {
            error.textContent = 'No se pudo confirmar la entrada. Reintenta con los mismos datos para evitar duplicarla.';
        } finally {
            guardar.disabled = false;
            cerrar.disabled = false;
        }
    });
}

function actualizarProductoRecibido(tbody, producto, stock) {
    const plantilla = document.getElementById('productos-template');
    const id = producto.value;
    const etiqueta = producto.textContent.trim();
    let opcion = Array.from(plantilla.options).find(item => item.value === id);
    if (!opcion) {
        opcion = new Option('', id);
        opcion.dataset.sku = producto.dataset.sku;
        opcion.dataset.precioPublico = producto.dataset.precioPublico;
        opcion.dataset.precioMayorista = producto.dataset.precioMayorista;
        plantilla.add(opcion);

        const sku = producto.dataset.sku;
        const busqueda = new Option('', etiqueta + ' [SKU: ' + (sku || 'S/S') + ']');
        busqueda.dataset.id = id;
        busqueda.dataset.sku = sku;
        document.getElementById('lista-productos-venta').append(busqueda);
    }
    opcion.text = etiqueta + ' — Stock: ' + stock;
    opcion.dataset.stock = stock;

    let enCarrito = false;
    tbody.querySelectorAll('.venta-select').forEach(select => {
        const existente = Array.from(select.options).find(item => item.value === id);
        if (existente) {
            existente.dataset.stock = stock;
            existente.text = opcion.text;
        } else {
            select.add(opcion.cloneNode(true));
        }
        if (select.value === id) {
            enCarrito = true;
            select.closest('.venta-item-row').dataset.maxStock = stock;
        }
    });
    if (!enCarrito) addRowVenta(tbody, id);
    validateStockRows(tbody);
}

// ── Agregar fila ─────────────────────────────────────────
function addRowVenta(tbody, initialProductId = null, enfocar = true) {
    const selectTemplate = document.getElementById('productos-template');
    if (!selectTemplate) return;

    const options = Array.from(selectTemplate.options)
        .map(o => {
            const opcion = o.cloneNode(true);
            opcion.toggleAttribute('selected', Boolean(initialProductId) && o.value === String(initialProductId));
            return opcion.outerHTML;
        }).join('');

    const rowHtml = `
    <div class="row align-items-center border rounded py-3 px-2 mb-3 venta-item-row bg-white shadow-sm">
      <div class="col-12 col-md-5 mb-3 mb-md-0">
        <label class="d-md-none fw-bold small text-muted">Producto</label>
        <select name="producto_id[]" class="form-select venta-select border-primary fw-bold" required>
          <option value="" disabled selected>-- Elija Producto --</option>
          ${options}
        </select>
        <div class="mt-2"><span class="badge bg-success text-white stock-label px-3 py-2 border border-success">Stock: --</span></div>
        <button type="button" class="btn btn-sm btn-outline-primary mt-2 venta-cambiar-presentacion d-none"></button>
        <p class="small text-muted mt-2 mb-0 venta-presentacion-pendiente d-none">
          <span>Falta configurar la presentación en el catálogo.</span>
          <a class="d-none venta-configurar-presentacion" target="_blank" rel="noopener">Configurar presentación</a>
        </p>
        <label class="form-check mt-2 venta-fraccionamiento d-none">
          <input class="form-check-input venta-abrir-envase" type="checkbox" value="1" disabled>
          <span class="form-check-label small">Abrir una presentación completa si falta stock</span>
          <span class="d-block small text-muted venta-fraccionamiento-disponible"></span>
        </label>
      </div>
      <div class="col-12 col-md-2 mb-3 mb-md-0">
        <label class="d-md-none fw-bold small text-muted">Cantidad</label>
        <div class="input-group">
          <button type="button" class="btn btn-outline-secondary btn-minus px-3 fw-bold fs-5">-</button>
          <input type="number" name="cantidad[]" class="form-control text-center fw-bold venta-cantidad" min="0.001" step="any" value="1" required>
          <button type="button" class="btn btn-outline-secondary btn-plus px-3 fw-bold fs-5">+</button>
        </div>
      </div>
      <div class="col-12 col-md-2 mb-3 mb-md-0">
        <label class="d-md-none fw-bold small text-muted">Precio U.</label>
        <div class="input-group">
          <span class="input-group-text bg-light text-muted fw-bold">Q</span>
          <input type="number" name="precio_unitario[]" class="form-control venta-precio fw-bold" min="0" step="0.01" value="0" required>
        </div>
      </div>
      <div class="col-8 col-md-2 mb-2 mb-md-0 text-md-end text-start">
        <label class="d-md-none fw-bold small text-muted d-block">Subtotal</label>
        <span class="fw-bold text-success fs-4 subtotal-cell">Q 0.00</span>
      </div>
      <div class="col-4 col-md-1 text-end">
        <button type="button" class="btn btn-outline-danger btn-remove-row w-100 w-md-auto py-2"><i class="bi bi-trash fs-5"></i></button>
      </div>
      <div class="col-12 small text-danger venta-error-fila mt-2" role="alert" hidden></div>
    </div>`;

    tbody.insertAdjacentHTML('beforeend', rowHtml);

    const lastRow = tbody.lastElementChild;
    const sel = lastRow.querySelector('.venta-select');
    const cambiar = lastRow.querySelector('.venta-cambiar-presentacion');
    const pendiente = lastRow.querySelector('.venta-presentacion-pendiente');
    const configurar = lastRow.querySelector('.venta-configurar-presentacion');
    cambiar.addEventListener('click', () => {
        sel.value = cambiar.dataset.destino;
        lastRow.querySelector('.venta-cantidad').value = 1;
        sel.dispatchEvent(new Event('change'));
        const abrir = lastRow.querySelector('.venta-abrir-envase');
        abrir.checked = !abrir.disabled;
        validateStockRows(tbody);
        lastRow.querySelector('.venta-cantidad').focus();
    });
    
    if (sel) {
        sel.addEventListener('change', () => {
            const currentTipo = document.getElementById('tipo-precio')?.value || 'publico';
            const option = sel.selectedOptions[0];
            if (!option || !option.value) return;

            const precio = currentTipo === 'mayorista' 
                           ? (option.dataset.precioMayorista || 0) 
                           : (option.dataset.precioPublico || 0);
            
            const stock = option.dataset.stock || 0;
            lastRow.querySelector('.venta-precio').value = precio;
            lastRow.querySelector('.stock-label').textContent = 'Stock: ' + stock;
            lastRow.dataset.maxStock = stock;
            const envases = Number(option.dataset.envases) || 0;
            const factor = Number(option.dataset.factor) || 0;
            const unidadOrigen = option.dataset.unidadOrigen || '';
            const unidadDestino = option.dataset.unidadDestino || '';
            const abrir = lastRow.querySelector('.venta-abrir-envase');
            abrir.checked = false;
            abrir.disabled = envases < 1 || factor < 1;
            abrir.name = 'abrir_envase[' + option.value + ']';
            Object.assign(lastRow.dataset, { envases, factor, unidadOrigen, unidadDestino });
            lastRow.querySelector('.venta-fraccionamiento').classList.toggle('d-none', abrir.disabled);
            lastRow.querySelector('.venta-fraccionamiento-disponible').textContent =
                envases + ' ' + unidadOrigen + ' en stock · 1 ' + unidadOrigen + ' = ' + factor + ' × ' + unidadDestino;
            const destino = option.dataset.fraccionDestino || '0';
            const unidad = option.dataset.fraccionUnidad || '';
            cambiar.dataset.destino = destino;
            cambiar.textContent = 'Vender por ' + unidad.toLowerCase();
            cambiar.classList.toggle('d-none', destino === '0' || !Array.from(sel.options).some(o => o.value === destino));
            pendiente.classList.toggle('d-none', !unidad || destino !== '0');
            const configUrl = option.dataset.fraccionConfigurar;
            configurar.classList.toggle('d-none', !configUrl);
            if (configUrl) configurar.href = configUrl;
            
            validateStockRows(tbody);
            recalcRowVenta(lastRow);
            recalcTotalVenta();
        });
        
        // Si hay una selección inicial, disparar el cambio
        if (initialProductId) {
            sel.dispatchEvent(new Event('change'));
            // Focus en cantidad
            if (enfocar) setTimeout(() => lastRow.querySelector('.venta-cantidad')?.focus(), 50);
        }
    }
    return lastRow;
}

// ── Validar Stock en la fila ──
function validateStockRows(tbody) {
    const rows = Array.from(tbody.querySelectorAll('.venta-item-row'));
    const productoPorFila = rows.map(row => row.querySelector('.venta-select').value);
    const cantidades = new Map();
    rows.forEach((row, i) => {
        const producto = productoPorFila[i];
        const grupo = cantidades.get(producto) || { cantidad: 0, abrir: false };
        grupo.cantidad += Number(row.querySelector('.venta-cantidad').value) || 0;
        grupo.abrir ||= row.querySelector('.venta-abrir-envase').checked;
        cantidades.set(producto, grupo);
    });
    rows.forEach((row, i) => validateStockRow(row, cantidades.get(productoPorFila[i])));
}

function validateStockRow(tr, grupo) {
    const qtyInput = tr.querySelector('.venta-cantidad');
    const qty = Math.round(grupo.cantidad * 1000) / 1000;
    const stock = parseFloat(tr.dataset.maxStock) || 0;
    const disponibles = Number(tr.dataset.envases) || 0;
    const factor = Number(tr.dataset.factor) || 0;
    const faltante = Math.max(0, Math.round((qty - stock) * 1000) / 1000);
    const envases = grupo.abrir && factor > 0 ? Math.min(disponibles, Math.ceil(faltante / factor)) : 0;
    const max = stock + envases * factor;

    if (qty > max) {
        qtyInput.classList.add('is-invalid');
        qtyInput.classList.remove('is-valid');
    } else {
        qtyInput.classList.remove('is-invalid');
        qtyInput.classList.add('is-valid');
    }

    const stockLabel = tr.querySelector('.stock-label');
    if (stockLabel) {
        if (tr.dataset.maxStock === undefined || tr.dataset.maxStock === '') {
             stockLabel.textContent = 'Stock: --';
             stockLabel.className = 'badge bg-secondary text-white stock-label px-3 py-2 border';
             return;
        }

        const remaining = max - qty;
        const saldo = new Intl.NumberFormat('es-GT', { maximumFractionDigits: 3 }).format(remaining);
        stockLabel.textContent = envases > 0 && remaining >= 0
            ? 'Al confirmar: ' + envases + ' ' + tr.dataset.unidadOrigen + ' → ' + envases * factor + ' × ' +
              tr.dataset.unidadDestino + ' · Quedan ' + saldo
            : 'Stock restante: ' + saldo;
        
        if (remaining < 0) {
            stockLabel.className = 'badge bg-danger text-white stock-label px-3 py-2 border';
        } else if (remaining === 0) {
            stockLabel.className = 'badge bg-warning text-dark stock-label px-3 py-2 border';
        } else {
            stockLabel.className = 'badge bg-success text-white stock-label px-3 py-2 border border-success';
        }
    }
}

// ── Recalcular fila ──────────────────────────────────────
function recalcRowVenta(tr) {
    const qtyInput = tr.querySelector('.venta-cantidad');
    const priceInput = tr.querySelector('.venta-precio');
    const qty = parseFloat(qtyInput?.value) || 0;
    const precio = parseFloat(priceInput?.value) || 0;
    const cell = tr.querySelector('.subtotal-cell');
    if (cell) cell.textContent = 'Q ' + (qty * precio).toFixed(2);
}

// ── Recalcular total ─────────────────────────────────────
function recalcTotalVenta() {
    let total = 0;
    document.querySelectorAll('#venta-items .subtotal-cell').forEach(c => {
        total += parseFloat(c.textContent.replace('Q ', '')) || 0;
    });
    const el = document.getElementById('venta-total');
    if (el) el.textContent = 'Q ' + total.toFixed(2);
}


