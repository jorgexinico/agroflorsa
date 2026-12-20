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
use Models\Fraccionamiento;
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
            ? Fraccionamiento::presentaciones($sucursal_id)
            : [];
        $destinosPorOrigen = array_column($presentaciones, null, 'origen_id');
        $unidadesFraccionadas = array_column(Fraccionamiento::REGLAS, 'destino');
        $productos = Producto::fetchRaw(
            "SELECT p.*, um.abreviatura AS unidad_abreviatura, COALESCE(iep.cantidad, 0) AS stock
             FROM productos p
             JOIN unidades_medida um ON um.id = p.unidad_id
             LEFT JOIN inventario_existencias_producto iep ON iep.producto_id = p.id AND iep.sucursal_id = :suc
             WHERE p.activo = 1
             ORDER BY p.nombre, um.abreviatura",
            [':suc' => $sucursal_id]
        );
        $productosPorId = array_column($productos, null, 'id');
        $productos = array_filter($productosPorId, static fn(array $producto): bool =>
            $producto['stock'] > 0 || ($presentaciones[$producto['id']]['stock_origen'] ?? 0) >= 1
        );
        $clientes   = Cliente::getActivos();
        $sucursales = ($rol === 'admin') ? Sucursal::getActivas() : [];
        $alertas    = [];
        $carrito = [];
        $erroresFila = [];
        $erroresProducto = [];
        $cliente_id = null;
        $tipo_pago = 'contado';
        $metodo = 'efectivo';
        $tipoPrecio = 'publico';
        $observacion = '';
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
            $observacion = is_string($_POST['observacion'] ?? null) ? trim($_POST['observacion']) : '';
            $metodo = $_POST['metodo_pago'] ?? 'efectivo';
            $tipoPrecio = ($_POST['tipo_precio'] ?? '') === 'mayorista' ? 'mayorista' : 'publico';

            $abrirEnvase    = $_POST['abrir_envase'] ?? $_POST['abrir_quintal'] ?? [];
            $token = $_POST['csrf_fraccionamiento'] ?? '';

            foreach ((array)($_POST['producto_id'] ?? []) as $i => $id) {
                $id = filter_var($id, FILTER_VALIDATE_INT) ?: 0;
                $producto = $productosPorId[$id] ?? null;
                $nombre = $producto['nombre'] ?? ($id > 0 ? "Producto #{$id}" : 'Producto sin seleccionar');
                if (!$producto && $id > 0) {
                    $guardado = ActiveRecord::fetchFirstRaw('SELECT nombre FROM productos WHERE id=:id', [':id'=>$id]);
                    $nombre = $guardado['nombre'] ?? $nombre;
                }
                $cantidad = $_POST['cantidad'][$i] ?? '';
                $precio = $_POST['precio_unitario'][$i] ?? '';
                $carrito[] = [
                    'id'=>$id, 'nombre'=>$nombre,
                    'cantidad'=>is_scalar($cantidad) ? (string)$cantidad : '',
                    'precio'=>is_scalar($precio) ? (string)$precio : '',
                    'abrir'=>($abrirEnvase[$id] ?? '') === '1',
                ];
            }

            if (!$fechaValida) {
                Venta::setAlerta('danger', 'Selecciona una fecha de venta válida.');
                $alertas = Venta::getAlertas();
            } elseif ($abrirEnvase && (!is_array($abrirEnvase) || !is_string($token)
                || empty($_SESSION['venta_fraccionamiento_csrf'])
                || !hash_equals($_SESSION['venta_fraccionamiento_csrf'], $token))) {
                Venta::setAlerta('danger', 'Actualiza la página antes de abrir una presentación completa.');
                $alertas = Venta::getAlertas();
            } elseif (!$carrito) {
                Venta::setAlerta('danger', 'Agrega al menos un producto a la venta');
                $alertas = Venta::getAlertas();
            } else {
                $db = ActiveRecord::getDB();
                $db->beginTransaction();

                try {
                    $cantidadesPorProducto = [];
                    foreach ($carrito as $i => $fila) {
                        $prod_id = $fila['id'];
                        $producto = $productosPorId[$prod_id] ?? null;
                        $cantidad = (float)$fila['cantidad'];
                        $precio = (float)$fila['precio'];
                        if (!$producto) {
                            $erroresFila[$i][] = 'No está disponible en el catálogo de ventas.';
                            continue;
                        }
                        $costo = (float)$producto['precio_compra'];
                        if (!preg_match('/\A(?:\d{1,15}(?:\.\d{1,3})?|\.\d{1,3})\z/', $fila['cantidad']) || $cantidad <= 0) {
                            $erroresFila[$i][] = 'Ingresa una cantidad positiva con hasta tres decimales.';
                        } else {
                            $cantidadesPorProducto[$prod_id] = round(($cantidadesPorProducto[$prod_id] ?? 0) + $cantidad, 3);
                        }
                        if (!preg_match('/\A(?:\d{1,10}(?:\.\d{1,2})?|\.\d{1,2})\z/', $fila['precio'])) {
                            $erroresFila[$i][] = 'Ingresa un precio válido con hasta dos decimales.';
                        } elseif ($precio < $costo) {
                            $erroresFila[$i][] = "El precio ingresado es " . formatMoney($precio)
                                . ' y el costo es ' . formatMoney($costo) . '.';
                        }
                    }

                    ksort($cantidadesPorProducto);
                    foreach ($cantidadesPorProducto as $prod_id => $cantidad) {
                        $par = $presentaciones[$prod_id] ?? null;
                        if (!$par || ($abrirEnvase[$prod_id] ?? '') !== '1') continue;

                        $stock = Fraccionamiento::stockBloqueado($sucursal_id, $prod_id);
                        $faltante = round($cantidad - $stock, 3);
                        if ($faltante <= 0) continue;

                        $turno = ActiveRecord::fetchFirstRaw(
                            "SELECT id FROM turnos WHERE id = :id AND usuario_id = :usr
                             AND sucursal_id = :suc AND estado = 'abierto' FOR UPDATE",
                            [':id' => $turno_id, ':usr' => $_SESSION['usuario_id'], ':suc' => $sucursal_id]
                        );
                        if (!$turno) throw new \RuntimeException('Abre un turno en esta sucursal para convertir existencias.');

                        try {
                            Fraccionamiento::abrir(
                                $sucursal_id, (int)$_SESSION['usuario_id'], $par,
                                (int)ceil($faltante / $par['factor']),
                                $cantidadesPorProducto[$par['origen_id']] ?? 0
                            );
                        } catch (\RuntimeException $e) {
                            if ($e instanceof \PDOException) throw $e;
                            $erroresProducto[$prod_id][] = $e->getMessage();
                        }
                    }

                    $lotesPorProducto = [];
                    foreach ($cantidadesPorProducto as $prod_id => $cantidad) {
                        $stock = Inventario::getStock($sucursal_id, $prod_id);
                        if (isset($erroresProducto[$prod_id])) continue;
                        if ($stock < $cantidad) {
                            $erroresProducto[$prod_id][] = "Stock insuficiente en esta sucursal. Disponible: {$stock}; solicitado: {$cantidad}.";
                            continue;
                        }
                        $lotesPorProducto[$prod_id] = in_array(strtolower($productosPorId[$prod_id]['unidad_abreviatura']), $unidadesFraccionadas, true)
                            || isset($destinosPorOrigen[$prod_id])
                            || Inventario::tieneLotesRecepcionRapida($sucursal_id, $prod_id);
                        if ($lotesPorProducto[$prod_id]) {
                            try {
                                $actual = Fraccionamiento::stockBloqueado($sucursal_id, $prod_id);
                                // Las existencias sin fecha o sin lote registrado también cuentan en ventas.
                                Fraccionamiento::partidas($sucursal_id, $prod_id, $cantidad, $actual);
                            } catch (\RuntimeException $e) {
                                if ($e instanceof \PDOException) throw $e;
                                $erroresProducto[$prod_id][] = $e->getMessage();
                            }
                        }
                    }
                    if ($erroresFila || $erroresProducto) {
                        throw new \RuntimeException('Revisa los productos marcados y vuelve a confirmar la venta.');
                    }

                    // ─── Crear encabezado de venta ───
                    $venta              = new Venta();
                    $venta->turno_id    = $turno_id;
                    $venta->sucursal_id = $sucursal_id;
                    $venta->cliente_id  = $cliente_id;
                    $venta->tipo_pago   = $tipo_pago;
                    $venta->observacion = s($observacion);
                    $venta->estado      = 'emitida';
                    $venta->fecha       = $fechaVenta . ' ' . $ahora->format('H:i:s');
                    $venta->total       = 0;
                    $resultado          = $venta->crear();
                    $venta_id           = (int)$resultado['id'];

                    $totalVenta = 0;

                    // ─── Crear detalle y descontar inventario ───
                    foreach ($carrito as $fila) {
                        $prod_id = $fila['id'];
                        $cantidad = (float)$fila['cantidad'];
                        $precio = (float)$fila['precio'];

                        $subtotal    = round($cantidad * $precio, 2);
                        $totalVenta += $subtotal;

                        // Costo unitario del último movimiento de compra
                        $costoUnitario = (float)$productosPorId[$prod_id]['precio_compra'];
                        $partidas = [['lote_id' => null, 'cantidad' => $cantidad]];
                        if ($lotesPorProducto[$prod_id]) {
                            $stock = Fraccionamiento::stockBloqueado($sucursal_id, $prod_id);
                            $partidas = Fraccionamiento::partidas(
                                $sucursal_id, $prod_id, $cantidad, $stock
                            );
                        }
                        if (!Inventario::ajustarStock($sucursal_id, $prod_id, -$cantidad)) {
                            $erroresProducto[$prod_id][] = 'Cambió la existencia disponible. Revisa la cantidad.';
                            throw new \RuntimeException('Revisa los productos marcados y vuelve a confirmar la venta.');
                        }

                        $subtotalAsignado = 0.0;
                        $cantidadAsignada = 0.0;
                        foreach ($partidas as $partida) {
                            $cantidadPartida = (float)$partida['cantidad'];
                            $loteId = isset($partida['lote_id']) ? (int)$partida['lote_id'] : null;
                            if ($loteId !== null && !Inventario::ajustarStockLote($sucursal_id, $loteId, -$cantidadPartida)) {
                                $erroresProducto[$prod_id][] = 'Cambió la existencia del lote. Revisa la cantidad.';
                                throw new \RuntimeException('Revisa los productos marcados y vuelve a confirmar la venta.');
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
                    redirectTo('/ventas/detalle?id=' . $venta_id . '&registrada=1');

                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    $mensaje = $e instanceof \RuntimeException && !($e instanceof \PDOException)
                        ? $e->getMessage()
                        : 'No se pudo guardar la venta. El carrito se conservó para que puedas reintentar.';
                    Venta::setAlerta('danger', s($mensaje));
                    $alertas = Venta::getAlertas();
                }
            }
        }

        foreach ($carrito as $i => &$fila) {
            $fila['errores'] = array_merge($erroresFila[$i] ?? [], $erroresProducto[$fila['id']] ?? []);
            if (isset($productosPorId[$fila['id']]) && $productosPorId[$fila['id']]['stock'] <= 0
                && ($presentaciones[$fila['id']]['stock_origen'] ?? 0) < 1) {
                $productos[$fila['id']] = $productosPorId[$fila['id']];
            }
        }
        unset($fila);

        $router->render('ventas/nueva', [
            'titulo'    => 'Nueva Venta',
            'productos' => $productos,
            'presentaciones' => $presentaciones,
            'destinosPorOrigen' => $destinosPorOrigen,
            'csrfFraccionamiento' => $_SESSION['venta_fraccionamiento_csrf'] ?? '',
            'clientes'  => $clientes,
            'alertas'   => $alertas,
            'puedeElegirFecha' => $puedeElegirFecha,
            'fechaVenta'      => $fechaVenta,
            'carrito' => $carrito,
            'clienteId' => $cliente_id,
            'tipoPago' => $tipo_pago,
            'metodoPago' => $metodo,
            'tipoPrecio' => $tipoPrecio,
            'observacion' => $observacion,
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
