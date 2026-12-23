<?php
namespace Controllers;
use PDO, PDOStatement, Exception;
function file_get_contents($path) {
    if ($path !== 'php://input') throw new Exception('Entrada inesperada');
    return json_encode($GLOBALS['entrada']);
}
// Ejecutar con php tests/tomas.php. Base efímera, sin credenciales ni conexión a la tienda.
if (PHP_SAPI !== 'cli') exit;
ob_start();
require __DIR__.'/../models/ActiveRecord.php';
foreach (['Inventario','TomaInventarioDetalle','AjusteInventario','AjusteDetalle','TomaInventario'] as $modelo) {
    require __DIR__."/../models/$modelo.php";
}
require __DIR__.'/../controllers/TomasInventarioController.php';
use Models\TomaInventarioDetalle as Detalle;
use Models\Inventario;
use Model\ActiveRecord;
function isAuth() {}
function comprobar($valor, $mensaje) {
    if (!$valor) throw new Exception($mensaje);
}
class PruebaPDO extends PDO {
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);
    }
}
$db=new PruebaPDO('sqlite::memory:');
ActiveRecord::setDB($db);
$db->exec("CREATE TABLE tomas_inventario(id INTEGER, sucursal_id INTEGER,estado,fecha_fin,usuario_id,observacion,fecha_inicio);
CREATE TABLE sucursales(id INTEGER);
INSERT INTO sucursales VALUES(1);
CREATE TABLE tomas_inventario_detalle(id INTEGER PRIMARY KEY,toma_id INTEGER,producto_id,stock_sistema,conteo_fisico,diferencia,estado,fecha_conteo);
CREATE TABLE productos(id,nombre,sku,unidad_id,marca_id,categoria_id,precio_compra,maneja_vencimiento);
CREATE TABLE unidades_medida(id,nombre);
CREATE TABLE marcas(id,nombre);
CREATE TABLE categorias(id,nombre);
CREATE TABLE inventario_existencias_producto(id INTEGER PRIMARY KEY,producto_id INTEGER,sucursal_id INTEGER,cantidad NUMERIC);
CREATE TABLE ajustes_inventario(id INTEGER PRIMARY KEY,sucursal_id,usuario_id,motivo,fecha);
CREATE TABLE ajuste_detalle(id INTEGER PRIMARY KEY,ajuste_id,producto_id,lote_id,cantidad);
CREATE TABLE inventario_movimientos(sucursal_id,producto_id,lote_id,tipo,referencia_tipo,referencia_id,signo,cantidad,costo_unitario);
INSERT INTO tomas_inventario VALUES(1,1,'en_progreso',NULL,1,'','2026-01-01');
INSERT INTO productos VALUES(1,'A','A',1,1,1,5,0),(2,'B','B',1,1,1,10,0);
INSERT INTO inventario_existencias_producto VALUES(1,1,1,90),(2,2,1,12),(3,2,2,88);
INSERT INTO tomas_inventario_detalle VALUES(1,1,1,100,97,-3,'contado',NULL),(2,1,2,8,0,0,'pendiente',NULL);");
$filas=Detalle::getByToma(1);
comprobar(count($filas)===2,'Sucursal incorrecta');
comprobar(Detalle::cambio($filas[0])===-3.0,'Conservar venta posterior');
comprobar(Detalle::cambio($filas[1])===-12.0,'Pendiente con saldo actualizado');
$db->beginTransaction();
foreach ($filas as $d) comprobar(Inventario::ajustarStock(1,$d['producto_id'],Detalle::cambio($d)),'Ajuste');
comprobar(array_map('intval',array_column(Detalle::getByToma(1),'actual'))===[87,0],'Saldo');
comprobar(!Inventario::ajustarStock(1,1,-100),'Saldo insuficiente');
$db->rollBack();
comprobar(Detalle::getByToma(1)===$filas,'Reversión');
echo "OK saldos, ventas, pendientes y reversión\n";
$_SESSION=['sucursal_id'=>1,'usuario_id'=>1];
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['toma_id'=>1];
function solicitar($metodo) {
    ob_start();
    TomasInventarioController::$metodo();
    return json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);
}
$_POST['sucursal_id']=1;
comprobar(str_contains(solicitar('crear')['error'], 'Ya existe'), 'Prevenir aperturas simultáneas');
$entrada=['toma_id'=>1,'id'=>2,'version'=>$filas[1]['version'],'modo'=>'reemplazar','conteo'=>7];
$guardado=solicitar('guardarDetalle');
comprobar($guardado['ok'] && $guardado['fila']['diferencia']==-5,'Primer conteo');
comprobar(!solicitar('guardarDetalle')['ok'],'Rechazo de escritura obsoleta');
$entrada['version']=$guardado['fila']['version'];
$entrada['modo']='deshacer';
comprobar(solicitar('guardarDetalle')['fila']['estado']==='pendiente','Deshacer');
$entrada=['toma_id'=>1,'id'=>1,'version'=>$filas[0]['version'],'modo'=>'sumar','conteo'=>3];
comprobar(!solicitar('guardarDetalle')['ok'],'Evitar sumar tras una venta');
$db->exec('UPDATE inventario_existencias_producto SET cantidad=100 WHERE id=1');
$suma=solicitar('guardarDetalle');
comprobar($suma['ok'] && $suma['fila']['conteo_fisico']==100,'Sumar');
$entrada['version']=$suma['fila']['version'];
$entrada['modo']='deshacer';
comprobar(solicitar('guardarDetalle')['fila']['conteo_fisico']==97,'Recuperar el conteo anterior');
$db->exec('UPDATE inventario_existencias_producto SET cantidad=90 WHERE id=1');
echo "OK captura, suma, deshacer y concurrencia\n";
$_POST['firma']=solicitar('revisar')['firma'];
$db->exec('UPDATE inventario_existencias_producto SET cantidad=1 WHERE id=1');
comprobar(!solicitar('finalizar')['ok'],'Firma desactualizada');
$_POST['firma']=solicitar('revisar')['firma'];
comprobar(!solicitar('finalizar')['ok'],'Impedir cierre parcial');
comprobar($db->query('SELECT COUNT(*) FROM ajustes_inventario')->fetchColumn()==0,'Reversión del ajuste');
$db->exec('UPDATE inventario_existencias_producto SET cantidad=90 WHERE id=1');
$_POST['firma']=solicitar('revisar')['firma'];
comprobar(solicitar('finalizar')['ok'],'Cierre válido');
comprobar(!solicitar('finalizar')['ok'],'Doble cierre');
comprobar(!solicitar('guardarDetalle')['ok'],'Bloqueo de toma cerrada');
comprobar(array_map('intval',array_column(Detalle::getByToma(1),'actual'))===[87,0],'Saldo final');
comprobar($db->query('SELECT COUNT(*) FROM inventario_movimientos')->fetchColumn()==2,'Movimientos');
echo "OK revisión, cierre, conflictos y movimientos\n";
