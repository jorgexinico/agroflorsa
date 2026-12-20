<div class="card">
  <div class="card-header">Facturar recepción #<?= (int)$recepcion->id ?></div>
  <div class="card-body">
    <p>La mercancía ya está en inventario. Guarda los datos de la factura para completar la compra.</p>
    <?php if ($error !== ''): ?><p class="alert alert-danger" role="alert"><?= s($error) ?></p><?php endif; ?>
    <ul class="list-group mb-3">
      <?php foreach ($items as $item): ?>
        <li class="list-group-item">
          <?= s($item['producto_nombre']) ?> · <?= s($item['cantidad']) ?> <?= s($item['unidad_abreviatura']) ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <form method="post" action="<?= s(url('/compras/facturar-recepcion?id=' . $recepcion->id)) ?>">
      <input type="hidden" name="csrf" value="<?= s($csrf) ?>">
      <div class="row g-3 mb-3">
        <div class="col-md-4">
          <label class="form-label" for="factura-proveedor">Proveedor</label>
          <select class="form-select" id="factura-proveedor" name="proveedor_id" required>
            <option value="">Selecciona un proveedor</option>
            <?php foreach ($proveedores as $proveedor): ?>
              <option value="<?= (int)$proveedor->id ?>" <?= $proveedor->id === $proveedorId ? 'selected' : '' ?>>
                <?= s($proveedor->nombre) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label" for="factura-recepcion">Número de factura</label>
          <input class="form-control" type="text" id="factura-recepcion" name="factura" value="<?= s($factura) ?>" maxlength="50" required>
        </div>
        <div class="col-md-2">
          <label class="form-label" for="recepcion-costo">Costo unitario</label>
          <input class="form-control" type="number" id="recepcion-costo" name="costo" value="<?= s($costo) ?>" min="0" step="0.0001" required>
        </div>
        <div class="col-md-2">
          <label class="form-label" for="recepcion-pago">Tipo de pago</label>
          <select class="form-select" id="recepcion-pago" name="tipo_pago">
            <option value="contado" <?= $tipo === 'contado' ? 'selected' : '' ?>>Contado</option>
            <option value="credito" <?= $tipo === 'credito' ? 'selected' : '' ?>>Crédito</option>
          </select>
        </div>
      </div>
      <button class="btn btn-primary" type="submit">Vincular factura</button>
      <a class="btn btn-outline-secondary" href="<?= s(url('/compras')) ?>">Volver a compras</a>
    </form>
  </div>
</div>
