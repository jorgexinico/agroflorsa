<?php
namespace Models;

use Model\ActiveRecord;

class TomaInventarioDetalle extends ActiveRecord {

    protected static $tabla = 'tomas_inventario_detalle';
    protected static $idTabla = 'id';
    protected static $columnasDB = ['id', 'toma_id', 'producto_id', 'stock_sistema', 'conteo_fisico', 'diferencia', 'estado', 'fecha_conteo'];

    public function __construct(array $args = []) {
        $this->sincronizar($args);
    }

    public ?int $id = null;
    public ?int $toma_id = null;
    public ?int $producto_id = null;
    public float $stock_sistema = 0;
    public float $conteo_fisico = 0;
    public float $diferencia = 0;
    public string $estado = 'pendiente';
    public ?string $fecha_conteo = null;

    public ?string $producto_nombre = null;
    public ?string $producto_sku = null;
    public ?string $unidad_nombre = null;

    public static function getByToma(int $toma_id, bool $bloquear = false, int $detalle = 0): array {
        $sql = "SELECT d.*, p.nombre producto_nombre, p.sku producto_sku, u.nombre unidad_nombre,
                    m.nombre marca, c.nombre categoria, p.precio_compra costo, p.maneja_vencimiento,
                    COALESCE(e.cantidad,0) actual
                FROM tomas_inventario_detalle d
                JOIN tomas_inventario t ON t.id=d.toma_id
                JOIN productos p ON p.id=d.producto_id
                LEFT JOIN unidades_medida u ON u.id=p.unidad_id
                LEFT JOIN marcas m ON m.id=p.marca_id
                LEFT JOIN categorias c ON c.id=p.categoria_id
                LEFT JOIN inventario_existencias_producto e
                    ON e.producto_id=d.producto_id AND e.sucursal_id=t.sucursal_id
                WHERE d.toma_id=?";
        $params = [$toma_id];
        if ($detalle) {
            $sql .= ' AND d.id=?';
            $params[] = $detalle;
        }
        $sql .= ' ORDER BY d.id';
        if ($bloquear) $sql .= ' FOR UPDATE';
        $filas = self::fetchRaw($sql, $params);
        foreach ($filas as &$fila) {
            $campos = ['id','estado','stock_sistema','conteo_fisico','diferencia','fecha_conteo'];
            $fila['version'] = hash('sha256', json_encode(array_map(fn($k) => (string)$fila[$k], $campos)));
        }
        return $filas;
    }

    public static function cambio(array $fila): float {
        return $fila['estado'] === 'pendiente' ? -(float)$fila['actual'] : (float)$fila['diferencia'];
    }
}
