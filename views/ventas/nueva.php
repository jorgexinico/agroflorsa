<?php // views/ventas/nueva.php — Formulario de nueva venta con tabla dinámica ?>
<?php if (empty($_SESSION['turno_id'])): ?>
<div class="alert alert-danger">
  <i class="bi bi-exclamation-triangle me-2"></i>No hay turno abierto.
  <a href="<?= $base ?>/turnos/abrir" class="alert-link">Abre un turno primero.</a>
</div>
<?php return; endif; ?>

<div class="card">
  <div class="card-header"><i class="bi bi-cart-plus me-2 text-success"></i>Nueva Venta</div>
  <div class="card-body">
    <?php include __DIR__ . '/../templates/alertas.php'; ?>
    <?php if (array_filter(array_column($carrito, 'errores'))): ?>
    <ul class="small text-danger mb-3">
      <?php foreach ($carrito as $fila): ?>
        <?php if ($fila['errores']): ?>
          <li><strong><?= s($fila['nombre']) ?></strong> <?= s(implode(' ', $fila['errores'])) ?></li>
        <?php endif; ?>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <div class="row align-items-center mb-3">
      <div class="col-md-6">
        <h1 class="h3 mb-0">Nueva Venta</h1>
      </div>
      <?php if (!empty($sucursales)): ?>
      <div class="col-md-6 text-md-end">
        <div class="d-inline-flex align-items-center gap-2">
          <label class="small fw-bold text-muted text-nowrap mb-0">Vender desde:</label>
          <select class="form-select form-select-sm" style="width: 200px;" onchange="window.location.href='?sucursal_id='+this.value">
            <?php foreach ($sucursales as $suc): ?>
            <option value="<?= $suc->id ?>" <?= $suc->id == $sucursal_id ? 'selected' : '' ?>>
              <?= s($suc->nombre) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($carrito): ?>
    <script id="carrito-venta-enviado" type="application/json"><?= json_encode(
        $carrito, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?></script>
    <?php endif; ?>

    <!-- Hidden select template para JS -->
    <select id="productos-template" class="d-none">
      <?php foreach ($productos as $p): ?>
      <?php
      $par = $presentaciones[$p['id']] ?? null;
      $destino = $destinosPorOrigen[$p['id']] ?? null;
      $regla = \Models\Fraccionamiento::REGLAS[strtolower($p['unidad_abreviatura'])] ?? null;
      ?>
      <option value="<?= $p['id'] ?>"
              data-precio-publico="<?= (float)$p['precio_publico'] ?>"
              data-precio-mayorista="<?= (float)$p['precio_mayorista'] ?>"
              data-sku="<?= s($p['sku'] ?? '') ?>"
              data-stock="<?= (float)$p['stock'] ?>"
              data-envases="<?= (int)floor((float)($par['stock_origen'] ?? 0)) ?>"
              data-factor="<?= (int)($par['factor'] ?? 0) ?>"
              data-unidad-origen="<?= s($par['unidad_origen'] ?? '') ?>"
              data-unidad-destino="<?= s($par['unidad_destino'] ?? '') ?>"
              data-fraccion-destino="<?= (int)($destino['destino_id'] ?? 0) ?>"
              data-fraccion-unidad="<?= s($destino['unidad_destino'] ?? ($regla['destino'] ?? '')) ?>"
              data-fraccion-configurar="<?= $regla && !$destino && ($_SESSION['usuario_rol'] ?? '') === 'admin'
                  ? s(url('/productos/crear?fraccionar_desde=' . $p['id'])) : '' ?>"
              data-maneja-vencimiento="<?= (int)$p['maneja_vencimiento'] ?>">
        <?= s($p['nombre']) ?> (<?= s($p['unidad_abreviatura'] ?? '') ?>) — Stock: <?= (float)$p['stock'] ?>
      </option>
      <?php endforeach; ?>
    </select>

    <form id="form-nueva-venta" method="POST" action="">
      <?php if ($presentaciones): ?>
      <input type="hidden" name="csrf_fraccionamiento" value="<?= s($csrfFraccionamiento) ?>">
      <?php endif; ?>
      <div class="row g-3 mb-4">
        <div class="col-12 col-md-5">
          <label class="form-label fw-semibold">Cliente</label>
          <select name="cliente_id" class="form-select">
            <option value="">Consumidor final</option>
            <?php foreach ($clientes as $c): ?>
            <option value="<?= $c->id ?>" <?= $c->id === $clienteId ? 'selected' : '' ?>><?= s($c->nombre) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <!-- Radios / Select para Tipo de Precio -->
        <div class="col-12 col-md-3">
          <label class="form-label fw-semibold">Tipo de Precio</label>
          <select id="tipo-precio" name="tipo_precio" class="form-select text-primary fw-bold">
            <option value="publico">Precio Público</option>
            <option value="mayorista" <?= $tipoPrecio === 'mayorista' ? 'selected' : '' ?>>Precio Mayorista</option>
          </select>
        </div>
        <div class="col-12 col-md-2">
          <label class="form-label fw-semibold">Tipo pago</label>
          <select name="tipo_pago" id="tipo-pago" class="form-select">
            <option value="contado">Contado</option>
            <option value="credito" <?= $tipoPago === 'credito' ? 'selected' : '' ?>>Crédito</option>
          </select>
        </div>
        <div class="col-12 col-md-2" id="metodo-pago-wrap">
          <label class="form-label fw-semibold">Método de pago</label>
          <select name="metodo_pago" class="form-select">
            <option value="efectivo">Efectivo</option>
            <option value="transferencia" <?= $metodoPago === 'transferencia' ? 'selected' : '' ?>>Transferencia</option>
            <option value="tarjeta" <?= $metodoPago === 'tarjeta' ? 'selected' : '' ?>>Tarjeta</option>
            <option value="otro" <?= $metodoPago === 'otro' ? 'selected' : '' ?>>Otro</option>
          </select>
        </div>
        <?php if ($puedeElegirFecha): ?>
        <div class="col-12 col-md-4">
          <label for="fecha-venta" class="form-label fw-semibold">Fecha de venta</label>
          <input type="date" id="fecha-venta" name="fecha_venta" class="form-control"
                 value="<?= s($fechaVenta) ?>" min="1000-01-01" max="9999-12-31" required>
        </div>
        <?php endif; ?>
        <div class="<?= $puedeElegirFecha ? 'col-12 col-md-8' : 'col-12' ?>">
          <label class="form-label fw-semibold">Observación</label>
          <input type="text" name="observacion" class="form-control" value="<?= s($observacion) ?>" placeholder="Opcional">
        </div>
      </div>

      <!-- Tabla de productos -->
      <div class="card border mb-3">
        <div class="card-header bg-light d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
          <span class="fw-semibold">Productos</span>
          <div class="d-flex flex-wrap gap-2">
            <button type="button" id="btn-recepcion-rapida" class="btn btn-sm btn-outline-primary">Registrar entrada rápida</button>
            <button type="button" id="btn-add-item" class="btn btn-sm btn-outline-success">
              <i class="bi bi-plus-circle me-1"></i>Agregar producto
            </button>
          </div>
        </div>
        <div class="mb-4 bg-light p-3 rounded border sticky-top shadow-sm z-3" style="top: 15px;">
          <label class="form-label fw-bold text-success"><i class="bi bi-search me-1"></i>Buscador de Productos (Nombre o SKU)</label>
          <input type="text" id="buscar-producto-venta" class="form-control form-control-lg border-success border-2 shadow-sm" 
                 placeholder="Escribe el nombre o escanea el SKU del producto..." list="lista-productos-venta" autofocus>
          <datalist id="lista-productos-venta">
            <?php foreach ($productos as $p): ?>
            <option value="<?= s($p['nombre'] . ' (' . $p['unidad_abreviatura'] . ')') ?> [SKU: <?= s($p['sku'] ?? 'S/S') ?>]" data-id="<?= $p['id'] ?>" data-sku="<?= s($p['sku'] ?? '') ?>"></option>
            <?php endforeach; ?>
          </datalist>
          <div class="form-text mt-2"><i class="bi bi-info-circle me-1"></i>Al seleccionar un producto, se añadirá automáticamente a la lista de abajo.</div>
        </div>
        <p id="recepcion-venta-aviso" class="small text-success px-3" role="status"></p>

        <!-- Estilos para la vista móvil híbrida -->
        <style>
          @media (max-width: 768px) {
            .sticky-mobile-bar {
              position: fixed;
              bottom: 0;
              left: 0;
              right: 0;
              background: #fff;
              z-index: 1030;
              box-shadow: 0 -4px 10px rgba(0,0,0,0.15);
              padding: 15px;
            }
            .padding-bottom-mobile {
              padding-bottom: 140px; /* Para que no se oculte detrás del sticky bar */
            }
          }
          .venta-item-row { transition: all 0.2s ease; }
          .venta-item-row:nth-child(odd) { background-color: #ffffff !important; }
          .venta-item-row:nth-child(even) { background-color: #eef2f7 !important; }
          .venta-item-row:hover { filter: brightness(0.97); }
        </style>

        <div class="padding-bottom-mobile">
          <!-- Encabezados de PC -->
          <div class="d-none d-md-flex row fw-bold bg-light p-2 border-bottom align-items-center">
            <div class="col-md-5">Producto</div>
            <div class="col-md-2 text-center">Cantidad</div>
            <div class="col-md-2">Precio U.</div>
            <div class="col-md-2 text-end">Subtotal</div>
            <div class="col-md-1"></div>
          </div>

          <!-- Contenedor dinámico -->
          <div id="venta-items" class="d-flex flex-column gap-2 mt-2"></div>
        </div>
      </div>

      <!-- Barra flotante de cobro (sticky en móvil) -->
      <div class="sticky-mobile-bar bg-light p-3 border-top rounded mt-4">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-center gap-3">
          <div class="w-100 text-center text-md-start">
              <span class="text-muted fw-bold d-block d-md-inline me-md-2">TOTAL ESTIMADO</span>
              <h2 class="mb-0 text-primary fw-bold d-inline" id="venta-total">Q 0.00</h2>
          </div>
          <div class="d-flex w-100 gap-2 justify-content-center justify-content-md-end">
            <button type="button" id="btn-clear-cart-local" class="btn btn-outline-danger d-none flex-grow-1 flex-md-grow-0">
              <i class="bi bi-trash3"></i> Vaciar
            </button>
            <a href="<?= $base ?>/ventas" class="btn btn-outline-secondary flex-grow-1 flex-md-grow-0">Cancelar</a>
            <button type="submit" class="btn btn-primary btn-lg shadow-sm flex-grow-1 flex-md-grow-0 text-nowrap">
              <i class="bi bi-check2-circle me-1"></i>Confirmar Venta
            </button>
          </div>
        </div>
      </div>
    </form>
    <dialog id="recepcion-rapida" class="border rounded-3 p-0 shadow" style="width:min(32rem, calc(100% - 2rem))"
            aria-labelledby="recepcion-rapida-titulo">
      <form id="form-recepcion-rapida" class="p-3 p-sm-4" method="post" action="<?= s(url('/ventas/recepcion-rapida')) ?>">
        <h2 id="recepcion-rapida-titulo" class="h5">Registrar entrada rápida</h2>
        <p class="small text-muted">Ingresa lo que ya recibiste en la sucursal del turno. Podrás facturarlo después en Compras.</p>
        <input type="hidden" name="csrf" value="<?= s($csrfRecepcion) ?>">
        <input type="hidden" name="clave" value="<?= s($claveRecepcion) ?>">
        <label for="recepcion-producto" class="form-label">Producto</label>
        <select id="recepcion-producto" name="producto_id" class="form-select" required>
          <option value="">Selecciona un producto</option>
          <?php foreach ($catalogoRecepcion as $producto): ?>
            <option value="<?= (int)$producto['id'] ?>" data-sku="<?= s($producto['sku'] ?? '') ?>"
                    data-precio-publico="<?= (float)$producto['precio_publico'] ?>"
                    data-precio-mayorista="<?= (float)$producto['precio_mayorista'] ?>">
              <?= s($producto['nombre'] . ' (' . $producto['unidad_abreviatura'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div class="row g-3 mt-1">
          <div class="col-sm-6">
            <label for="recepcion-cantidad" class="form-label">Cantidad recibida</label>
            <input type="number" min="0.001" step="0.001" id="recepcion-cantidad" name="cantidad" class="form-control" required>
          </div>
          <div class="col-sm-6">
            <label for="recepcion-vencimiento" class="form-label">Vencimiento (opcional)</label>
            <input type="date" id="recepcion-vencimiento" name="vencimiento" class="form-control">
          </div>
          <div class="col-12">
            <label for="recepcion-proveedor" class="form-label">Proveedor</label>
            <select id="recepcion-proveedor" name="proveedor_id" class="form-select">
              <option value="0">Indicar después</option>
              <?php foreach ($proveedoresRecepcion as $proveedor): ?>
                <option value="<?= (int)$proveedor->id ?>"><?= s($proveedor->nombre) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <p id="recepcion-error" class="text-danger small mt-2 mb-0" role="alert"></p>
        <div class="d-flex justify-content-end gap-2 mt-3">
          <button type="button" id="btn-cancelar-recepcion" class="btn btn-outline-secondary">Cerrar</button>
          <button type="submit" class="btn btn-primary">Registrar entrada</button>
        </div>
      </form>
    </dialog>
  </div>
</div>

<script src="<?= s(asset('build/js/ventas.js') . '&t=' . filemtime(__DIR__ . '/../../public/build/js/ventas.js')) ?>"></script>
