<?php
namespace Controllers;

use MVC\Router;
use Models\Venta;
use Models\VentaDetalle;
use Models\PagoVenta;
use Models\Turno;
use Models\Producto;
use Models\Cliente;
use Models\Inventario;
use Models\FraccionamientoQuintal;
use Models\CuentaPorCobrar;
use Models\Sucursal;
use Model\ActiveRecord;


/**
 * VentasController — Módulo de ventas con control de inventario y turno.
 */
class VentasController {

    public static function index(Router $router): void {
        isAuth();
        $sucursal_id = (int)($_SESSION['sucursal_id'] ?? 0);
        $fecha       = $_GET['fecha'] ?? date('Y-m-d');
        $rol         = $_SESSION['usuario_rol'] ?? '';

        if ($rol === 'admin') {
            // Admin: ve todas las sucursales si no tiene sucursal_id, o filtra por la que tenga
            if ($sucursal_id > 0) {
                $ventas = Venta::getBySucursa($sucursal_id, $fecha);
            } else {
                $ventas = Venta::fetchRaw(
                    "SELECT v.*, c.nombre AS cliente_nombre, s.nombre AS sucursal_nombre
                     FROM ventas v
                     LEFT JOIN clientes c ON c.id = v.cliente_id
                     LEFT JOIN sucursales s ON s.id = v.sucursal_id
                     WHERE v.estado != 'anulada' AND DATE(v.fecha) = :fecha
                     ORDER BY v.fecha DESC",
                    [':fecha' => $fecha]
                );
            }
        } else {
            // Vendedor: ve sus ventas (con o sin turno activo)
            $usuario_id = (int)($_SESSION['usuario_id'] ?? 0);
            $ventas = Venta::getByUsuario($usuario_id, $fecha);
        }

        // Obtener detalles para el acordeón
        $detallesPorVenta = [];
        if (!empty($ventas)) {
            $ids = array_column($ventas, 'id');
            $placeholders = str_repeat('?,', count($ids) - 1) . '?';
            
            $todosLosDetalles = ActiveRecord::fetchRaw(
                "SELECT vd.*, p.nombre AS producto_nombre, u.abreviatura AS unidad
                 FROM venta_detalle vd
                 JOIN productos p ON p.id = vd.producto_id
                 JOIN unidades_medida u ON u.id = p.unidad_id
                 WHERE vd.venta_id IN ($placeholders)",
                $ids
            );

            foreach ($todosLosDetalles as $det) {
                $detallesPorVenta[$det['venta_id']][] = $det;
            }
        }

        $router->render('ventas/index', [
            'titulo'           => 'Historial de Ventas',
            'ventas'           => $ventas,
            'detallesPorVenta' => $detallesPorVenta,
            'fecha'            => $fecha,
        ]);
    }

    /**
     * Nueva venta — formulario para agregar productos al carrito.
     * Requiere turno activo en sesión.
     */
    public static function nueva(Router $router): void {
        isAuth();

        if (empty($_SESSION['turno_id'])) {
            redirectTo('/turnos/abrir');
        }

        $rol = $_SESSION['usuario_rol'] ?? '';
        $sucursal_id = (int)($_SESSION['sucursal_id'] ?? 0);
        
        // Si es admin, puede elegir otra sucursal vía GET para ver stock
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && $rol === 'admin' && isset($_GET['sucursal_id'])) {
            $sucursal_id = (int)$_GET['sucursal_id'];
        }

        $presentaciones = $sucursal_id === (int)($_SESSION['sucursal_id'] ?? 0)
            ? FraccionamientoQuintal::presentaciones($sucursal_id)
            : [];
        $quintalesVinculados = array_fill_keys(array_column($presentaciones, 'quintal_id'), true);
        $productos = Producto::fetchRaw(
            "SELECT p.*, um.abreviatura AS unidad_abreviatura, COALESCE(iep.cantidad, 0) AS stock
             FROM productos p
             JOIN unidades_medida um ON um.id = p.unidad_id
             LEFT JOIN inventario_existencias_producto iep ON iep.producto_id = p.id AND iep.sucursal_id = :suc
             WHERE p.activo = 1 AND (iep.cantidad > 0 OR um.abreviatura = 'lb')
             ORDER BY p.nombre, um.abreviatura",
            [':suc' => $sucursal_id]
        );
        $productosPorId = array_column($productos, null, 'id');
        $productos = array_values(array_filter($productos, static fn(array $producto): bool =>
            $producto['stock'] > 0 || ($presentaciones[$producto['id']]['stock_quintal'] ?? 0) >= 1
        ));
        $clientes   = Cliente::getActivos();
        $sucursales = ($rol === 'admin') ? Sucursal::getActivas() : [];
        $alertas    = [];
        $puedeElegirFecha = $rol === 'admin';
        $ahora = new \DateTimeImmutable();
        $fechaVenta = $ahora->format('Y-m-d');
        if ($presentaciones && empty($_SESSION['venta_fraccionamiento_csrf'])) {
            $_SESSION['venta_fraccionamiento_csrf'] = bin2hex(random_bytes(32));
        }
        $_SESSION['recepcion_venta_csrf'] ??= bin2hex(random_bytes(32));

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $fechaValida = true;
            if ($puedeElegirFecha && array_key_exists('fecha_venta', $_POST)) {
                $fechaSolicitada = $_POST['fecha_venta'];
                $fechaValida = is_string($fechaSolicitada)
                    && preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $fechaSolicitada, $partes) === 1
                    && checkdate((int)$partes[2], (int)$partes[3], (int)$partes[1]);
                if ($fechaValida) {
                    $fechaVenta = $fechaSolicitada;
                }
            }

            $turno_id    = (int)$_SESSION['turno_id'];
            $sucursal_id = (int)$_SESSION['sucursal_id'];
            $cliente_id  = !empty($_POST['cliente_id']) ? (int)$_POST['cliente_id'] : null;
            $tipo_pago   = $_POST['tipo_pago']   ?? 'contado';
            $observacion = htmlspecialchars(trim($_POST['observacion'] ?? ''));

            $items_producto = $_POST['producto_id']     ?? [];
            $items_cantidad  = $_POST['cantidad']         ?? [];
            $items_precio    = $_POST['precio_unitario']  ?? [];
            $abrirQuintal    = $_POST['abrir_quintal'] ?? [];
            $token = $_POST['csrf_fraccionamiento'] ?? '';

            if (!$fechaValida) {
                Venta::setAlerta('danger', 'Selecciona una fecha de venta válida.');
                $alertas = Venta::getAlertas();
            } elseif ($abrirQuintal && (!is_array($abrirQuintal) || !is_string($token)
                || empty($_SESSION['venta_fraccionamiento_csrf'])
                || !hash_equals($_SESSION['venta_fraccionamiento_csrf'], $token))) {
                Venta::setAlerta('danger', 'Actualiza la página antes de abrir un quintal.');
                $alertas = Venta::getAlertas();
            } elseif (empty($items_producto)) {
                Venta::setAlerta('danger', 'Agrega al menos un producto a la venta');
                $alertas = Venta::getAlertas();
            } else {
                $db = ActiveRecord::getDB();
                $db->beginTransaction();

                try {
                    $cantidadesPorProducto = [];
                    foreach ($items_producto as $i => $prod_id) {
                        $prod_id  = (int)$prod_id;
                        $cantidad = (float)($items_cantidad[$i] ?? 0);
                        if ($prod_id <= 0 || $cantidad <= 0) continue;

                        if (!is_finite($cantidad) || abs($cantidad - round($cantidad, 3)) > 0.0000001) {
                            throw new \RuntimeException('La cantidad debe tener como máximo tres decimales.');
                        }
                        $cantidadesPorProducto[$prod_id] = round(($cantidadesPorProducto[$prod_id] ?? 0) + $cantidad, 3);
                    }
                    if (!$cantidadesPorProducto) {
                        throw new \RuntimeException('Agrega al menos un producto a la venta.');
                    }

                    ksort($cantidadesPorProducto);
                    foreach ($cantidadesPorProducto as $prod_id => $cantidad) {
                        $par = $presentaciones[$prod_id] ?? null;
                        if (!$par || ($abrirQuintal[$prod_id] ?? '') !== '1') continue;

                        $stock = FraccionamientoQuintal::stockBloqueado($sucursal_id, $prod_id);
                        $faltante = round($cantidad - $stock, 3);
                        if ($faltante <= 0) continue;

                        $turno = ActiveRecord::fetchFirstRaw(
                            "SELECT id FROM turnos WHERE id = :id AND usuario_id = :usr
                             AND sucursal_id = :suc AND estado = 'abierto' FOR UPDATE",
                            [':id' => $turno_id, ':usr' => $_SESSION['usuario_id'], ':suc' => $sucursal_id]
                        );
                        if (!$turno) throw new \RuntimeException('Abre un turno en esta sucursal para convertir existencias.');

                        FraccionamientoQuintal::abrir(
                            $sucursal_id,
                            (int)$_SESSION['usuario_id'],
                            $par,
                            (int)ceil($faltante / FraccionamientoQuintal::LIBRAS_POR_QUINTAL),
                            $cantidadesPorProducto[$par['quintal_id']] ?? 0
                        );
                    }

                    foreach ($cantidadesPorProducto as $prod_id => $cantidad) {
                        $stock = Inventario::getStock($sucursal_id, $prod_id);
                        if ($stock < $cantidad) {
                            $prod = Producto::find($prod_id);
                            throw new \Exception(
                                "Stock insuficiente para «{$prod->nombre}»: disponible {$stock}, solicitado {$cantidad}"
                            );
                        }
                    }

                    // ─── Crear encabezado de venta ───
                    $venta              = new Venta();
                    $venta->turno_id    = $turno_id;
                    $venta->sucursal_id = $sucursal_id;
                    $venta->cliente_id  = $cliente_id;
                    $venta->tipo_pago   = $tipo_pago;
                    $venta->observacion = $observacion;
                    $venta->estado      = 'emitida';
                    $venta->fecha       = $fechaVenta . ' ' . $ahora->format('H:i:s');
                    $venta->total       = 0;
                    $resultado          = $venta->crear();
                    $venta_id           = (int)$resultado['id'];

                    $totalVenta = 0;

                    // ─── Crear detalle y descontar inventario ───
                    foreach ($items_producto as $i => $prod_id) {
                        $prod_id  = (int)$prod_id;
                        $cantidad = (float)($items_cantidad[$i] ?? 0);
                        $precio   = (float)($items_precio[$i]   ?? 0);

                        if ($prod_id <= 0 || $cantidad <= 0) continue;

                        $subtotal    = round($cantidad * $precio, 2);
                        $totalVenta += $subtotal;

                        // Costo unitario del último movimiento de compra
                        $costoUnitario = Inventario::getCostoUnitario($prod_id);

                        // ─── VALIDACIÓN: No vender por debajo del costo ───
                        if ($precio < $costoUnitario) {
                            $prod = Producto::find($prod_id);
                            throw new \Exception(
                                "Precio insuficiente para «{$prod->nombre}»: el costo es Q" . number_format($costoUnitario, 2) . " y el precio de venta es Q" . number_format($precio, 2)
                            );
                        }

                        $producto = $productosPorId[$prod_id] ?? [];
                        $controlarLotes = strtolower($producto['unidad_abreviatura'] ?? '') === 'lb'
                            || isset($quintalesVinculados[$prod_id])
                            || Inventario::tieneLotesRecepcionRapida($sucursal_id, $prod_id);
                        $partidas = [['lote_id' => null, 'cantidad' => $cantidad]];
                        if ($controlarLotes) {
                            $stock = FraccionamientoQuintal::stockBloqueado($sucursal_id, $prod_id);
                            $partidas = FraccionamientoQuintal::partidas(
                                $sucursal_id, $prod_id, $cantidad, $stock, (bool)($producto['maneja_vencimiento'] ?? false)
                            );
                        }
                        if (!Inventario::ajustarStock($sucursal_id, $prod_id, -$cantidad)) {
                            throw new \RuntimeException('Cambió la existencia de un producto. Revisa el carrito antes de confirmar.');
                        }

                        $subtotalAsignado = 0.0;
                        $cantidadAsignada = 0.0;
                        foreach ($partidas as $partida) {
                            $cantidadPartida = (float)$partida['cantidad'];
                            $loteId = isset($partida['lote_id']) ? (int)$partida['lote_id'] : null;
                            if ($loteId !== null && !Inventario::ajustarStockLote($sucursal_id, $loteId, -$cantidadPartida)) {
                                throw new \RuntimeException('Cambió la existencia de un lote. Revisa el carrito antes de confirmar.');
                            }

                            $cantidadAsignada += $cantidadPartida;
                            $subtotalAcumulado = round($cantidadAsignada * $precio, 2);
                            $detalle = new VentaDetalle();
                            $detalle->venta_id = $venta_id;
                            $detalle->producto_id = $prod_id;
                            $detalle->lote_id = $loteId;
                            $detalle->cantidad = $cantidadPartida;
                            $detalle->precio_unitario = $precio;
                            $detalle->costo_unitario = $costoUnitario;
                            $detalle->subtotal = round($subtotalAcumulado - $subtotalAsignado, 2);
                            $detalle->crear();
                            $subtotalAsignado = $subtotalAcumulado;

                            Inventario::registrarMovimiento([
                                'sucursal_id' => $sucursal_id, 'producto_id' => $prod_id, 'lote_id' => $loteId,
                                'tipo' => 'venta', 'referencia_tipo' => 'ventas', 'referencia_id' => $venta_id,
                                'signo' => -1, 'cantidad' => $cantidadPartida,
                            ]);
                        }
                    }

                    // ─── Actualizar total ───
                    ActiveRecord::ejecutar(
                        "UPDATE ventas SET total = :total WHERE id = :id",
                        [':total' => $totalVenta, ':id' => $venta_id]
                    );

                    // ─── Registrar pago de contado ───
                    if ($tipo_pago === 'contado') {
                        $metodo = $_POST['metodo_pago'] ?? 'efectivo';
                        $pago           = new PagoVenta();
                        $pago->venta_id = $venta_id;
                        $pago->metodo   = $metodo;
                        $pago->monto    = $totalVenta;
                        $pago->fecha    = date('Y-m-d H:i:s');
                        $pago->crear();
                    } else {
                        // Crédito: crear cuenta por cobrar si hay cliente
                        if ($cliente_id) {
                            ActiveRecord::ejecutar(
                                "INSERT INTO cuentas_por_cobrar
                                 (cliente_id, venta_id, total, pagado, saldo, estado)
                                 VALUES (:cli, :vid, :total, 0, :total, 'pendiente')",
                                [':cli' => $cliente_id, ':vid' => $venta_id, ':total' => $totalVenta]
                            );
                        }
                    }

                    $db->commit();
                    redirectTo('/ventas/detalle?id=' . $venta_id);

                } catch (\Exception $e) {
                    $db->rollBack();
                    Venta::setAlerta('danger', $e->getMessage());
                    $alertas = Venta::getAlertas();
                }
            }
        }

        $router->render('ventas/nueva', [
            'titulo'    => 'Nueva Venta',
            'productos' => $productos,
            'presentaciones' => $presentaciones,
            'csrfFraccionamiento' => $_SESSION['venta_fraccionamiento_csrf'] ?? '',
            'clientes'  => $clientes,
            'alertas'   => $alertas,
            'puedeElegirFecha' => $puedeElegirFecha,
            'fechaVenta'      => $fechaVenta,
            'catalogoRecepcion' => Producto::fetchRaw(
                'SELECT p.id,p.nombre,p.sku,p.precio_publico,p.precio_mayorista,
                        u.abreviatura AS unidad_abreviatura
                 FROM productos p JOIN unidades_medida u ON u.id=p.unidad_id
                 WHERE p.activo=1 ORDER BY p.nombre,u.abreviatura'
            ),
            'proveedoresRecepcion' => \Models\Proveedor::getActivos(),
            'csrfRecepcion' => $_SESSION['recepcion_venta_csrf'],
            'claveRecepcion' => bin2hex(random_bytes(16)),
        ]);
    }

    public static function anular(Router $router): void {
        isAuth();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirectTo('/ventas');
        }

        $id    = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
        $venta = Venta::find($id);

        if (!$venta || $venta->estado === 'anulada') {
            redirectTo('/ventas?err=invalid');
        }

        $db = ActiveRecord::getDB();
        $db->beginTransaction();

        try {
            $marcarAnulada = $db->prepare("UPDATE ventas SET estado = 'anulada' WHERE id = :id AND estado <> 'anulada'");
            $marcarAnulada->execute([':id' => $id]);
            if ($marcarAnulada->rowCount() !== 1) {
                throw new \RuntimeException('La venta ya fue anulada.');
            }
            // ─── Revertir stock de cada item ───
            $items = VentaDetalle::getByVenta($id);
            foreach ($items as $item) {
                $prod_id  = (int)$item['producto_id'];
                $cantidad = (float)$item['cantidad'];
                $loteId = isset($item['lote_id']) ? (int)$item['lote_id'] : null;

                Inventario::ajustarStock($venta->sucursal_id, $prod_id, $cantidad);
                if ($loteId !== null) {
                    Inventario::ajustarStockLote($venta->sucursal_id, $loteId, $cantidad);
                }

                Inventario::registrarMovimiento([
                    'sucursal_id'    => $venta->sucursal_id,
                    'producto_id'    => $prod_id,
                    'lote_id'        => $loteId,
                    'tipo'           => 'anulacion',
                    'referencia_tipo'=> 'ventas',
                    'referencia_id'  => $id,
                    'signo'          => 1,
                    'cantidad'       => $cantidad,
                ]);
            }

            // ─── Anular cuenta por cobrar si aplica ───
            ActiveRecord::ejecutar(
                "UPDATE cuentas_por_cobrar SET estado = 'anulada' WHERE venta_id = :vid",
                [':vid' => $id]
            );

            $db->commit();
            redirectTo('/ventas/detalle?id=' . $id . '&ok=anulada');

        } catch (\Exception $e) {
            $db->rollBack();
            redirectTo('/ventas/detalle?id=' . $id . '&err=db');
        }
    }

    public static function detalle(Router $router): void {
        isAuth();
        $id    = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
        $venta = Venta::fetchFirstRaw(
            "SELECT v.*, c.nombre AS cliente_nombre, s.nombre AS sucursal_nombre
             FROM ventas v
             LEFT JOIN clientes c ON c.id = v.cliente_id
             JOIN sucursales s ON s.id = v.sucursal_id
             WHERE v.id = :id",
            [':id' => $id]
        );

        if (!$venta) {
            redirectTo('/ventas');
        }

        $detalle = VentaDetalle::getByVenta($id);
        $pagos   = PagoVenta::getByVenta($id);
        $cxc     = CuentaPorCobrar::getByVenta($id);

        $router->render('ventas/detalle', [
            'titulo'  => 'Detalle de Venta #' . $id,
            'venta'   => $venta,
            'detalle' => $detalle,
            'pagos'   => $pagos,
            'cxc'     => $cxc,
        ]);
    }

    public static function envio(Router $router): void {
        isAuth();
        $id = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
        $venta = Venta::fetchFirstRaw(
            "SELECT v.*, c.nombre AS cliente_nombre, c.nit AS cliente_nit, 
                    c.direccion AS cliente_direccion, c.telefono AS cliente_telefono,
                    s.telefono AS sucursal_telefono
             FROM ventas v
             LEFT JOIN clientes c ON c.id = v.cliente_id
             JOIN sucursales s ON s.id = v.sucursal_id
             WHERE v.id = :id",
            [':id' => $id]
        );

        if (!$venta) {
            redirectTo('/ventas');
        }

        $detalle = VentaDetalle::getByVenta($id);

        $router->render('ventas/envio', [
            'venta'   => $venta,
            'detalle' => $detalle,
            'layout'  => 'auth' // Utiliza auth o uno vacío para evitar el sidebar en la impresión
        ]);
    }

    public static function comprobante(Router $router): void {
        isAuth();
        $id = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
        $venta = Venta::fetchFirstRaw(
            "SELECT v.*, c.nombre AS cliente_nombre, c.nit AS cliente_nit, 
                    c.direccion AS cliente_direccion, c.telefono AS cliente_telefono,
                    s.telefono AS sucursal_telefono
             FROM ventas v
             LEFT JOIN clientes c ON c.id = v.cliente_id
             JOIN sucursales s ON s.id = v.sucursal_id
             WHERE v.id = :id",
            [':id' => $id]
        );

        if (!$venta) {
            redirectTo('/ventas');
        }

        $detalle = VentaDetalle::getByVenta($id);

        $router->render('ventas/comprobante', [
            'venta'   => $venta,
            'detalle' => $detalle,
            'layout'  => 'auth' // Sin sidebar para poder imprimirlo correctamente
        ]);
    }
}
