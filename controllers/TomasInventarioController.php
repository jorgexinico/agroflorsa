<?php
namespace Controllers;

use MVC\Router;
use Models\TomaInventario;
use Models\TomaInventarioDetalle;
use Models\Sucursal;
use Model\ActiveRecord;
use Models\Producto;

class TomasInventarioController {

    public static function index(Router $router): void {
        isAuth();
        
        $sucursal_id = $_SESSION['sucursal_id'] ?? 0;
        $rol = $_SESSION['usuario_rol'] ?? '';
        
        if ($rol === 'admin' || $rol === 'supervisor') {
            $tomas = TomaInventario::getTomas();
        } else {
            $tomas = TomaInventario::getTomasPorSucursal($sucursal_id);
        }

        $sucursales = Sucursal::getActivas();

        $router->render('inventario/tomas/index', [
            'titulo' => 'Tomas de Inventario',
            'tomas' => $tomas,
            'sucursales' => $sucursales,
            'sucursal_sesion' => $sucursal_id
        ]);
    }

    public static function crear(): void {
        isAuth();
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $sucursal_id = (int)($_POST['sucursal_id'] ?? 0);
            $observacion = trim($_POST['observacion'] ?? '');

            if (!self::acceso($sucursal_id)) {
                echo json_encode(['ok' => false, 'error' => 'Sucursal inválida']);
                return;
            }

            try {
                ActiveRecord::getDB()->beginTransaction();

                // Serializar aperturas por sucursal para evitar dos ajustes del mismo recorrido.
                if (!ActiveRecord::fetchFirstRaw('SELECT id FROM sucursales WHERE id=? FOR UPDATE', [$sucursal_id])) {
                    throw new \DomainException('Sucursal inválida.');
                }
                if (ActiveRecord::fetchFirstRaw("SELECT id FROM tomas_inventario WHERE sucursal_id=? AND estado='en_progreso' FOR UPDATE", [$sucursal_id])) {
                    throw new \DomainException('Ya existe una toma abierta para esta sucursal. Usa Continuar.');
                }
                $toma = new TomaInventario();
                $toma->sucursal_id = $sucursal_id;
                $toma->usuario_id = (int)$_SESSION['usuario_id'];
                $toma->observacion = $observacion;
                $toma->fecha_inicio = date('Y-m-d H:i:s');

                $resultado = $toma->crear();
                $toma_id = $resultado['id'];

                // Insertar todos los productos activos de la sucursal en el detalle
                // Haremos un query INSERT SELECT para ser eficientes
                $sql_insert = "
                    INSERT INTO tomas_inventario_detalle (toma_id, producto_id, stock_sistema, conteo_fisico, diferencia, estado)
                    SELECT :tid, p.id, COALESCE(iep.cantidad, 0), 0, 0, 'pendiente'
                    FROM productos p
                    LEFT JOIN inventario_existencias_producto iep ON iep.producto_id = p.id AND iep.sucursal_id = :sid
                    WHERE p.activo = 1
                ";
                
                ActiveRecord::ejecutar($sql_insert, [
                    ':tid' => $toma_id,
                    ':sid' => $sucursal_id
                ]);

                ActiveRecord::getDB()->commit();

                echo json_encode(['ok' => true, 'id' => $toma_id]);
            } catch (\Exception $e) {
                ActiveRecord::getDB()->rollBack();
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            }
        }
    }

    public static function conteo(Router $router): void {
        isAuth();
        
        $id = (int)($_GET['id'] ?? 0);
        $toma = TomaInventario::find($id);

        if (!$toma || !self::acceso($toma->sucursal_id)) {
            header('Location: /inventario/tomas');
            exit;
        }

        $sucursal = Sucursal::find($toma->sucursal_id);
        $detalles = TomaInventarioDetalle::getByToma($id);

        $marcas = \Models\Marca::all('nombre');
        $categorias = \Models\Categoria::whereArray(['activo' => 1]);
        $unidades = \Models\UnidadMedida::all();

        $router->render('inventario/tomas/conteo', [
            'titulo' => 'Conteo de Inventario - ' . $sucursal->nombre,
            'toma' => $toma,
            'detalles' => $detalles,
            'sucursal' => $sucursal,
            'marcas' => $marcas,
            'categorias' => $categorias,
            'unidades' => $unidades,
            'layout' => 'clean' // Usar layout limpio para máximo espacio
        ]);
    }

    private static function acceso(int $sucursal): bool {
        return $sucursal > 0 && ($sucursal === (int)($_SESSION['sucursal_id'] ?? 0)
            || in_array($_SESSION['usuario_rol'] ?? '', ['admin','supervisor'], true));
    }

    private static function abierta(int $id, bool $bloquear = true): array {
        $toma = ActiveRecord::fetchFirstRaw('SELECT * FROM tomas_inventario WHERE id=?'
            . ($bloquear ? ' FOR UPDATE' : ''), [$id]);
        if (!$toma || !self::acceso((int)$toma['sucursal_id']) || $toma['estado'] !== 'en_progreso') {
            throw new \DomainException('Toma cerrada o sin acceso. Vuelve al listado.');
        }
        return $toma;
    }

    private static function responder(callable $accion): void {
        isAuth();
        header('Content-Type: application/json');
        $db = ActiveRecord::getDB();
        try {
            $db->beginTransaction();
            $respuesta = $accion();
            $db->commit();
            echo json_encode(['ok'=>true] + $respuesta);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (!$e instanceof \DomainException) error_log((string)$e);
            echo json_encode(['ok'=>false, 'error'=>$e instanceof \DomainException
                ? $e->getMessage() : 'No se pudo completar la operación. Actualiza y revisa los datos.']);
        }
    }

    public static function guardarDetalle(): void {
        self::responder(function () {
            $data = json_decode(file_get_contents('php://input'), true);
            $tid = (int)($data['toma_id'] ?? 0);
            $id = (int)($data['id'] ?? 0);
            self::abierta($tid);
            $fila = $id ? (TomaInventarioDetalle::getByToma($tid, true, $id)[0] ?? null) : null;
            if (!$fila || $fila['version'] !== ($data['version'] ?? '')) {
                throw new \DomainException('El conteo cambió. Actualiza y comprueba la cantidad antes de continuar.');
            }
            $modo = $data['modo'] ?? '';
            $stock = (float)$fila['actual'];
            $fecha = date('Y-m-d H:i:s');
            $estado = 'contado';
            if ($modo === 'deshacer') {
                $undo = $_SESSION['undo_toma'][$tid] ?? [];
                if (($undo['version'] ?? '') !== $fila['version'] || $undo['usuario'] !== $_SESSION['usuario_id']) {
                    throw new \DomainException('Solo puedes deshacer tu último registro sin cambios posteriores.');
                }
                [$stock,$cantidad,$dif,$estado,$fecha] = $undo['antes'];
            } else {
                $n = $data['conteo'] ?? null;
                if (!in_array($modo, ['sumar','reemplazar'], true) ||
                    !is_numeric($n) || !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', (string)$n)) {
                    throw new \DomainException('Ingresa una cantidad válida con hasta dos decimales.');
                }
                $cantidad = (float)$n;
                if ($modo === 'sumar' && $fila['estado'] === 'contado') {
                    if (abs($stock - $fila['stock_sistema']) > 0.00001) {
                        throw new \DomainException('Hubo movimientos desde el conteo. Recuenta y reemplaza el total físico.');
                    }
                    $cantidad += (float)$fila['conteo_fisico'];
                }
                $dif = round($cantidad - $stock, 2);
                if ($cantidad > 99999999.99 || abs($dif) > 99999999.99) {
                    throw new \DomainException('Cantidad fuera del rango permitido.');
                }
            }
            if (!ActiveRecord::ejecutar('UPDATE tomas_inventario_detalle SET stock_sistema=?, conteo_fisico=?,
                    diferencia=?, estado=?, fecha_conteo=? WHERE id=?', [$stock,$cantidad,$dif,$estado,$fecha,$id])) {
                throw new \RuntimeException('No se guardó el conteo');
            }
            $nuevo = TomaInventarioDetalle::getByToma($tid, true, $id)[0];
            $_SESSION['undo_toma'][$tid] = $modo === 'deshacer' ? [] : [
                'version'=>$nuevo['version'], 'usuario'=>$_SESSION['usuario_id'],
                'antes'=>[$fila['stock_sistema'],$fila['conteo_fisico'],$fila['diferencia'],$fila['estado'],$fila['fecha_conteo']]
            ];
            return ['fila'=>$nuevo];
        });
    }

    public static function crearProductoRapido(): void {
        isAuth();
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $nombre = trim($_POST['nombre'] ?? '');
            $skuInput = trim($_POST['sku'] ?? '');
            $toma_id = (int)($_POST['toma_id'] ?? 0);

            if (!$nombre) {
                echo json_encode(['ok' => false, 'error' => 'Nombre requerido']);
                return;
            }

            try {
                ActiveRecord::getDB()->beginTransaction();

                // ─── Generación de SKU Automático (si no se proporciona) ───
                self::abierta($toma_id);
                $skuFinal = $skuInput;
                $marcaId = (int)($_POST['marca_id'] ?? 0) ?: null;
                $categoriaId = (int)($_POST['categoria_id'] ?? 0) ?: null;
                $unidadId = (int)($_POST['unidad_id'] ?? 0);

                if (empty($skuFinal)) {
                    $marcaRaw = '';
                    if ($marcaId) {
                        $m = \Models\Marca::find($marcaId);
                        $marcaRaw = $m ? $m->nombre : '';
                    }

                    $categoriaRaw = '';
                    if ($categoriaId) {
                        $c = \Models\Categoria::find($categoriaId);
                        $categoriaRaw = $c ? $c->nombre : '';
                    }

                    $unidadAbr = 'UND';
                    if ($unidadId) {
                        $u = \Models\UnidadMedida::find($unidadId);
                        $unidadAbr = $u ? $u->abreviatura : 'UND';
                    }

                    $marcaClean = preg_replace('/[^A-Za-z0-9]/', '', $marcaRaw);
                    $marcaPart = strtoupper(substr($marcaClean, 0, 4));
                    if (strlen($marcaPart) < 4) $marcaPart = str_pad($marcaPart, 4, 'X');
                    if (empty($marcaRaw)) $marcaPart = 'GENE';

                    $catClean = preg_replace('/[^A-Za-z0-9]/', '', $categoriaRaw);
                    $catPart = strtoupper(substr($catClean, 0, 4));
                    if (strlen($catPart) < 4) $catPart = str_pad($catPart, 4, 'X');
                    if (empty($categoriaRaw)) $catPart = 'XXXX';

                    $nombreClean = preg_replace('/[^A-Za-z0-9]/', '', $nombre);
                    $nombrePart = strtoupper(substr($nombreClean, 0, 4));
                    if (strlen($nombrePart) < 4) $nombrePart = str_pad($nombrePart, 4, 'X');

                    $abreviaturaReal = strtoupper($unidadAbr);

                    $baseSku = "{$marcaPart}-{$catPart}-{$nombrePart}-{$abreviaturaReal}";
                } else {
                    $baseSku = $skuFinal;
                }

                $skuFinal = $baseSku;
                $contadorSku = 1;
                
                while (!empty(Producto::where('sku', $skuFinal))) {
                    $contadorSku++;
                    $skuFinal = "{$baseSku}-{$contadorSku}";
                }

                $producto = new Producto();
                $producto->sincronizar([
                    'nombre' => $nombre,
                    'sku' => $skuFinal,
                    'precio_publico' => (float)($_POST['precio_publico'] ?? 0),
                    'precio_mayorista' => (float)($_POST['precio_mayorista'] ?? 0),
                    'precio_compra' => (float)($_POST['precio_compra'] ?? 0),
                    'marca_id' => $marcaId,
                    'categoria_id' => $categoriaId,
                    'unidad_id' => $unidadId,
                    'tipo' => $_POST['tipo'] ?? 'mercaderia',
                    'maneja_vencimiento' => isset($_POST['maneja_vencimiento']) ? 1 : 0,
                    'activo' => 1
                ]);
                
                $producto->creado_en = date('Y-m-d H:i:s');
                $resProd = $producto->crear();
                $producto_id = $resProd['id'];

                if ($toma_id > 0) {
                    $detalle = new TomaInventarioDetalle();
                    $detalle->sincronizar([
                        'toma_id' => $toma_id,
                        'producto_id' => $producto_id,
                        'stock_sistema' => 0,
                        'conteo_fisico' => 0,
                        'diferencia' => 0,
                        'estado' => 'pendiente'
                    ]);
                    $resDet = $detalle->crear();
                    $detalle_id = $resDet['id'];
                }

                ActiveRecord::getDB()->commit();

                // Recuperamos el nombre de la unidad para mandarlo al frontend
                $unidadNombre = 'Unidad';
                if ($unidadId) {
                    $u = \Models\UnidadMedida::find($unidadId);
                    if ($u) $unidadNombre = $u->nombre;
                }

                echo json_encode([
                    'ok' => true, 
                    'producto_id' => $producto_id,
                    'detalle_id' => $detalle_id ?? null,
                    'nombre' => $nombre,
                    'sku' => $skuFinal,
                    'unidad_nombre' => $unidadNombre
                ]);

            } catch (\Exception $e) {
                ActiveRecord::getDB()->rollBack();
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            }
        }
    }

    public static function revisar(): void {
        self::responder(function () {
            $id = (int)($_POST['toma_id'] ?? 0);
            self::abierta($id, false);
            $filas = TomaInventarioDetalle::getByToma($id);
            return ['filas'=>$filas, 'firma'=>hash('sha256', json_encode($filas, JSON_THROW_ON_ERROR))];
        });
    }

    public static function finalizar(): void {
        isAuth();
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $toma_id = (int)($_POST['toma_id'] ?? 0);
            
            $toma = TomaInventario::find($toma_id);
            if (!$toma || $toma->estado !== 'en_progreso') {
                echo json_encode(['ok' => false, 'error' => 'Toma inválida o ya finalizada']);
                return;
            }

            try {
                ActiveRecord::getDB()->beginTransaction();

                self::abierta($toma_id);
                $revision = TomaInventarioDetalle::getByToma($toma_id, true);
                $firma = hash('sha256', json_encode($revision, JSON_THROW_ON_ERROR));
                if (!hash_equals($firma, (string)($_POST['firma'] ?? ''))) {
                    throw new \DomainException('Hubo cambios. Vuelve a revisar el cierre.');
                }
                if (!array_filter($revision, fn($fila) => $fila['estado'] === 'contado')) {
                    throw new \DomainException('Confirma al menos un producto antes de cerrar.');
                }
                $toma->estado = 'completada';
                $toma->fecha_fin = date('Y-m-d H:i:s');
                if (!$toma->actualizar()['resultado']) throw new \RuntimeException('No se guardó el cierre.');

                // Aquí generaríamos el Ajuste de Inventario automático.
                // Por razones de seguridad, vamos a crear el encabezado del AjusteInventario
                $ajuste = new \Models\AjusteInventario();
                $ajuste->sucursal_id = $toma->sucursal_id;
                $ajuste->usuario_id = (int)$_SESSION['usuario_id'];
                $ajuste->fecha = date('Y-m-d H:i:s');
                $ajuste->motivo = 'Ajuste automático por Toma de Inventario #' . $toma->id;
                
                $resAjuste = $ajuste->crear();
                if (!$resAjuste['resultado']) throw new \RuntimeException('No se creó el ajuste.');
                $ajuste_id = (int)$resAjuste['id'];

                // La revisión ya incluye los saldos bloqueados de la sucursal.
                // En instalaciones antiguas el ENUM solo admite contado y pendiente.
                $estadoCero = 'no_contado';
                if (ActiveRecord::getDB()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
                    $col = ActiveRecord::fetchFirstRaw("SHOW COLUMNS FROM tomas_inventario_detalle LIKE 'estado'");
                    if (str_starts_with($col['Type'], 'enum(') && !str_contains($col['Type'], "'no_contado'")) {
                        $estadoCero = 'contado';
                    }
                }
                $guardarCero = ActiveRecord::getDB()->prepare("UPDATE tomas_inventario_detalle
                    SET stock_sistema=?, conteo_fisico=0, diferencia=?, estado=?, fecha_conteo=NULL WHERE id=?");
                foreach ($revision as $fila) {
                    if ($fila['estado'] !== 'pendiente') continue;
                    $delta = TomaInventarioDetalle::cambio($fila);
                    if (!$guardarCero->execute([$fila['actual'], $delta, $estadoCero, $fila['id']])) {
                        throw new \RuntimeException('No se pudo registrar un pendiente.');
                    }
                }

                $detalles = TomaInventarioDetalle::getByToma($toma_id);
                
                foreach ($detalles as $d) {
                    if ((float)$d['diferencia'] !== 0.0) {
                        // Crear detalle de ajuste
                        $detAjuste = new \Models\AjusteDetalle();
                        $detAjuste->ajuste_id = $ajuste_id;
                        $detAjuste->producto_id = (int)$d['producto_id'];
                        $detAjuste->cantidad = (float)$d['diferencia'];
                        if (!$detAjuste->crear()['resultado']) throw new \RuntimeException('No se guardó el detalle.');

                        // En vez de hacer queries manuales, usamos la misma lógica centralizada de inventario
                        $ok = \Models\Inventario::ajustarStock($toma->sucursal_id, $d['producto_id'], $d['diferencia']);
                        
                        if (!$ok) throw new \DomainException('Saldo insuficiente. Recuenta ' . $d['producto_nombre']);
                        $registrado = \Models\Inventario::registrarMovimiento([
                                'sucursal_id'     => $toma->sucursal_id,
                                'producto_id'     => $d['producto_id'],
                                'lote_id'         => null,
                                'tipo'            => 'ajuste',
                                'signo'           => $d['diferencia'] > 0 ? 1 : -1,
                                'cantidad'        => abs($d['diferencia']),
                                'referencia_tipo' => 'ajuste',
                                'referencia_id'   => $ajuste_id,
                                'costo_unitario'  => null
                        ]);
                        if (!$registrado) throw new \RuntimeException('No se guardó el movimiento.');
                    }
                }

                ActiveRecord::getDB()->commit();
                echo json_encode(['ok' => true]);
            } catch (\Throwable $e) {
                ActiveRecord::getDB()->rollBack();
                if (!$e instanceof \DomainException) error_log((string)$e);
                echo json_encode(['ok' => false, 'error' => $e instanceof \DomainException ? $e->getMessage() : 'Se revirtió el cierre. Revisa el registro del servidor.']);
            }
        }
    }
}
