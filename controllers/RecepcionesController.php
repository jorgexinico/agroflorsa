<?php

namespace Controllers;

use Model\ActiveRecord;
use Models\Compra;
use Models\CompraDetalle;
use Models\Inventario;
use Models\Lote;
use Models\Proveedor;
use MVC\Router;
use PDOException;
use RuntimeException;

class RecepcionesController
{
    public const PREFIJO = 'Recepcion rapida:';

    public static function registrar(): void
    {
        isAuthApi();
        $turno = (int)($_SESSION['turno_id'] ?? 0);
        $sucursal = (int)($_SESSION['sucursal_id'] ?? 0);
        $usuario = (int)$_SESSION['usuario_id'];
        $csrf = $_POST['csrf'] ?? '';
        $clave = $_POST['clave'] ?? '';
        $productoId = filter_var($_POST['producto_id'] ?? '', FILTER_VALIDATE_INT);
        $cantidad = $_POST['cantidad'] ?? '';
        $proveedor = filter_var($_POST['proveedor_id'] ?? '0', FILTER_VALIDATE_INT);
        $vencimiento = $_POST['vencimiento'] ?? '';

        if (!$turno || !$sucursal || !is_string($csrf) || empty($_SESSION['recepcion_venta_csrf'])
            || !hash_equals($_SESSION['recepcion_venta_csrf'], $csrf)) {
            self::error('Abre un turno y recarga Nueva Venta antes de registrar la entrada.', 403);
            return;
        }
        if (!is_string($clave) || !preg_match('/\A[a-f0-9]{32}\z/', $clave) || !$productoId
            || $proveedor === false || $proveedor < 0 || !is_string($cantidad)
            || !preg_match('/\A[0-9]{1,9}(\.[0-9]{1,3})?\z/', $cantidad) || (float)$cantidad <= 0
            || !is_string($vencimiento)) {
            self::error('Selecciona un producto e ingresa una cantidad positiva de hasta tres decimales.');
            return;
        }

        $db = ActiveRecord::getDB();
        $db->beginTransaction();
        try {
            // Serializa los reintentos del mismo turno y valida la sucursal en la base.
            if (!ActiveRecord::fetchFirstRaw(
                "SELECT id FROM turnos WHERE id=:id AND usuario_id=:usr AND sucursal_id=:suc
                 AND estado='abierto' FOR UPDATE",
                [':id' => $turno, ':usr' => $usuario, ':suc' => $sucursal]
            )) {
                throw new RuntimeException('El turno ya no está abierto en esta sucursal.');
            }
            $producto = ActiveRecord::fetchFirstRaw(
                'SELECT id FROM productos WHERE id=:id AND activo=1', [':id' => $productoId]
            );
            if (!$producto) throw new RuntimeException('El producto no está activo.');
            if ($vencimiento !== '' && (!preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $vencimiento, $fecha)
                || !checkdate((int)$fecha[2], (int)$fecha[3], (int)$fecha[1]) || $vencimiento < date('Y-m-d'))) {
                throw new RuntimeException('Ingresa una fecha de vencimiento válida y vigente.');
            }
            $referencia = self::PREFIJO . $turno . ':' . $clave;
            $existente = ActiveRecord::fetchFirstRaw(
                'SELECT c.id, c.estado, c.proveedor_id, d.producto_id, d.cantidad, d.fecha_vencimiento
                 FROM compras c JOIN compra_detalle d ON d.compra_id=c.id
                 WHERE c.sucursal_id=:suc AND c.observacion=:ref LIMIT 1',
                [':suc' => $sucursal, ':ref' => $referencia]
            );
            if ($existente) {
                if ((int)$existente['producto_id'] !== $productoId || (float)$existente['cantidad'] !== (float)$cantidad
                    || ($existente['fecha_vencimiento'] ?? '') !== $vencimiento
                    || ($existente['estado'] === 'borrador' && (int)$existente['proveedor_id'] !== $proveedor)) {
                    throw new RuntimeException('Esta solicitud ya se utilizó para una entrada distinta. Recarga Nueva Venta.');
                }
                $compraId = (int)$existente['id'];
            } else {
                $proveedorActivo = $proveedor ? Proveedor::find($proveedor) : null;
                if ($proveedor && (!$proveedorActivo || !$proveedorActivo->activo)) {
                    throw new RuntimeException('El proveedor no está activo.');
                }
                $compra = new Compra();
                $compra->sucursal_id = $sucursal;
                $compra->proveedor_id = $proveedor ?: null;
                $compra->fecha = date('Y-m-d H:i:s');
                $compra->estado = 'borrador';
                $compra->observacion = $referencia;
                $compraId = (int)$compra->crear()['id'];

                $lote = new Lote();
                $lote->producto_id = $productoId;
                $lote->codigo_lote = 'REC-' . $compraId;
                $lote->fecha_ingreso = date('Y-m-d');
                $lote->fecha_vencimiento = $vencimiento ?: null;
                $loteId = (int)$lote->crear()['id'];

                $detalle = new CompraDetalle();
                $detalle->compra_id = $compraId;
                $detalle->producto_id = $productoId;
                $detalle->lote_id = $loteId;
                $detalle->cantidad = (float)$cantidad;
                $detalle->fecha_vencimiento = $lote->fecha_vencimiento;
                $detalle->crear();

                Inventario::ajustarStock($sucursal, $productoId, (float)$cantidad);
                Inventario::ajustarStockLote($sucursal, $loteId, (float)$cantidad);
                Inventario::registrarMovimiento([
                    'sucursal_id' => $sucursal, 'producto_id' => $productoId, 'lote_id' => $loteId,
                    'tipo' => 'compra', 'referencia_tipo' => 'compras', 'referencia_id' => $compraId,
                    'signo' => 1, 'cantidad' => (float)$cantidad,
                ]);
            }

            $stock = Inventario::getStock($sucursal, $productoId);
            $db->commit();
            echo json_encode(['ok' => true, 'recepcion' => $compraId, 'stock' => $stock, 'clave' => bin2hex(random_bytes(16))]);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e instanceof RuntimeException && !$e instanceof PDOException) {
                self::error($e->getMessage());
            } else {
                error_log('Agroflorsa: no se pudo registrar la recepción rápida, código ' . $e->getCode());
                self::error('No se pudo guardar la entrada. Puedes reintentar con los mismos datos.', 500);
            }
        }
    }

    public static function facturar(Router $router): void
    {
        isAuth();
        isRole(['admin']);
        $id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT);
        $recepcion = $id ? Compra::find($id) : null;
        if (!$recepcion || $recepcion->estado !== 'borrador'
            || !str_starts_with($recepcion->observacion ?? '', self::PREFIJO)) {
            redirectTo('/compras');
        }

        $_SESSION['facturar_recepcion_csrf'] ??= bin2hex(random_bytes(32));
        $error = '';
        $factura = '';
        $proveedorId = $recepcion->proveedor_id;
        $costo = '';
        $tipo = 'contado';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $token = $_POST['csrf'] ?? '';
            $factura = is_string($_POST['factura'] ?? null) ? trim($_POST['factura']) : '';
            $proveedorId = filter_var($_POST['proveedor_id'] ?? '', FILTER_VALIDATE_INT);
            $costo = $_POST['costo'] ?? '';
            $tipo = $_POST['tipo_pago'] ?? '';
            if (!is_string($token) || !hash_equals($_SESSION['facturar_recepcion_csrf'], $token)
                || !$proveedorId || $factura === '' || mb_strlen($factura) > 50
                || !in_array($tipo, ['contado', 'credito'], true) || !is_string($costo)
                || !preg_match('/\A[0-9]{1,8}(\.[0-9]{1,4})?\z/', $costo)) {
                $error = 'Revisa la factura, selecciona un proveedor e ingresa un costo válido.';
            } else {
                $db = ActiveRecord::getDB();
                $db->beginTransaction();
                try {
                    $pendiente = ActiveRecord::fetchFirstRaw(
                        "SELECT id FROM compras WHERE id=:id AND estado='borrador'
                         AND observacion LIKE :prefijo FOR UPDATE",
                        [':id' => $id, ':prefijo' => self::PREFIJO . '%']
                    );
                    if (!$pendiente) throw new RuntimeException('La recepción ya fue facturada.');
                    $proveedor = Proveedor::find($proveedorId);
                    if (!$proveedor || !$proveedor->activo) throw new RuntimeException('El proveedor no está activo.');
                    $items = CompraDetalle::getByCompra($id);
                    if (count($items) !== 1) throw new RuntimeException('La recepción tiene un detalle inesperado.');
                    $item = $items[0];
                    $total = round((float)$item['cantidad'] * (float)$costo, 2);
                    ActiveRecord::ejecutar(
                        "UPDATE compras SET proveedor_id=:prov, factura=:factura, tipo_pago=:tipo,
                         estado='recibida', total=:total WHERE id=:id",
                        [':prov'=>$proveedorId, ':factura'=>s($factura), ':tipo'=>$tipo, ':total'=>$total, ':id'=>$id]
                    );
                    ActiveRecord::ejecutar(
                        'UPDATE compra_detalle SET costo_unitario=:costo, subtotal=:total WHERE id=:id',
                        [':costo'=>$costo, ':total'=>$total, ':id'=>$item['id']]
                    );
                    ActiveRecord::ejecutar('UPDATE lotes SET costo_unitario=:costo WHERE id=:id',
                        [':costo'=>$costo, ':id'=>$item['lote_id']]);
                    ActiveRecord::ejecutar(
                        "UPDATE inventario_movimientos SET costo_unitario=:costo
                         WHERE referencia_tipo='compras' AND referencia_id=:id AND tipo='compra'",
                        [':costo'=>$costo, ':id'=>$id]
                    );
                    ActiveRecord::ejecutar(
                        'UPDATE productos SET precio_compra=:costo
                         WHERE id=:id AND COALESCE(precio_compra,0)<:comparar',
                        [':costo'=>$costo, ':id'=>$item['producto_id'], ':comparar'=>$costo]
                    );
                    if ($tipo === 'credito') {
                        ActiveRecord::ejecutar(
                            "INSERT INTO cuentas_por_pagar (proveedor_id,compra_id,total,pagado,saldo,estado)
                             VALUES (:prov,:compra,:total,0,:saldo,'pendiente')",
                            [':prov'=>$proveedorId, ':compra'=>$id, ':total'=>$total, ':saldo'=>$total]
                        );
                    }
                    $db->commit();
                    redirectTo('/compras?ok=1');
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    if ($e instanceof PDOException && $e->getCode() === '23000') {
                        $error = 'La factura ya existe o los datos relacionados cambiaron.';
                    } elseif ($e instanceof RuntimeException && !$e instanceof PDOException) {
                        $error = $e->getMessage();
                    } else {
                        error_log('Agroflorsa: no se pudo facturar la recepción, código ' . $e->getCode());
                        $error = 'No se pudo guardar la factura. La recepción sigue pendiente.';
                    }
                }
            }
        }

        $router->render('compras/facturar-recepcion', [
            'titulo' => 'Facturar recepción', 'recepcion' => $recepcion, 'error' => $error,
            'items' => CompraDetalle::getByCompra($id), 'proveedores' => Proveedor::getActivos(),
            'csrf' => $_SESSION['facturar_recepcion_csrf'], 'factura' => $factura,
            'proveedorId' => $proveedorId, 'costo' => is_string($costo) ? $costo : '', 'tipo' => $tipo,
        ]);
    }

    private static function error(string $mensaje, int $codigo = 422): void
    {
        http_response_code($codigo);
        echo json_encode(['ok' => false, 'error' => $mensaje]);
    }
}
