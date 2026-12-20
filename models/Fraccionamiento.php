<?php
namespace Models;

use Model\ActiveRecord;
use RuntimeException;

class Fraccionamiento
{
    public const REGLAS = [
        'qq' => ['destino' => 'lb', 'factor' => 100],
        'l' => ['destino' => '1/8 litro', 'factor' => 8],
    ];

    public static function presentaciones(int $sucursal): array
    {
        $candidatas = ActiveRecord::fetchRaw(
            "SELECT destino.id AS destino_id, origen.id AS origen_id, origen.nombre,
                    uo.abreviatura AS unidad_origen, ud.abreviatura AS unidad_destino,
                    COALESCE(origen.precio_compra, 0) AS costo_origen,
                    COALESCE(e.cantidad, 0) AS stock_origen
             FROM productos destino
             JOIN unidades_medida ud ON ud.id = destino.unidad_id
             JOIN productos origen ON origen.nombre = destino.nombre AND origen.tipo = destino.tipo AND origen.activo = 1
                AND (origen.marca_id = destino.marca_id OR (origen.marca_id IS NULL AND destino.marca_id IS NULL))
                AND (origen.categoria_id = destino.categoria_id OR origen.categoria_id IS NULL OR destino.categoria_id IS NULL)
             JOIN unidades_medida uo ON uo.id = origen.unidad_id
             LEFT JOIN inventario_existencias_producto e ON e.producto_id = origen.id AND e.sucursal_id = :suc
             WHERE destino.activo = 1 AND (
                 (LOWER(uo.abreviatura) = 'qq' AND LOWER(ud.abreviatura) = 'lb')
                 OR (LOWER(uo.abreviatura) = 'l' AND LOWER(ud.abreviatura) = '1/8 litro')
             )",
            [':suc' => $sucursal]
        );

        $destinos = array_count_values(array_column($candidatas, 'destino_id'));
        $origenes = array_count_values(array_column($candidatas, 'origen_id'));
        $pares = [];
        foreach ($candidatas as $par) {
            // Si el catálogo tiene más de una coincidencia, no se elige un producto arbitrariamente.
            if ($destinos[$par['destino_id']] === 1 && $origenes[$par['origen_id']] === 1) {
                $par['factor'] = self::REGLAS[strtolower($par['unidad_origen'])]['factor'];
                $pares[$par['destino_id']] = $par;
            }
        }
        return $pares;
    }

    public static function stockBloqueado(int $sucursal, int $producto): float
    {
        $fila = ActiveRecord::fetchFirstRaw(
            'SELECT cantidad FROM inventario_existencias_producto
             WHERE sucursal_id = :suc AND producto_id = :prod FOR UPDATE',
            [':suc' => $sucursal, ':prod' => $producto]
        );
        return (float)($fila['cantidad'] ?? 0);
    }

    public static function partidas(
        int $sucursal, int $producto, float $cantidad, float $stock, bool $enteras = false
    ): array {
        $lotes = ActiveRecord::fetchRaw(
            'SELECT l.id AS lote_id, l.codigo_lote, l.fecha_vencimiento, l.costo_unitario, e.cantidad
             FROM inventario_existencias_lote e JOIN lotes l ON l.id = e.lote_id
             WHERE e.sucursal_id = :suc AND l.producto_id = :prod AND e.cantidad > 0
             ORDER BY l.fecha_vencimiento IS NULL, l.fecha_vencimiento, l.id FOR UPDATE',
            [':suc' => $sucursal, ':prod' => $producto]
        );
        $disponibleSinLote = max(0, round($stock - array_sum(array_column($lotes, 'cantidad')), 3));
        $hoy = date('Y-m-d');
        $partidas = [];
        $solicitado = $cantidad;
        foreach ($lotes as $lote) {
            $fecha = $lote['fecha_vencimiento'];
            if ($fecha !== null && $fecha < $hoy) {
                continue;
            }
            $disponible = $enteras ? floor((float)$lote['cantidad']) : (float)$lote['cantidad'];
            $tomar = min($cantidad, $disponible);
            if ($tomar > 0) {
                $lote['cantidad'] = $tomar;
                $partidas[] = $lote;
                $cantidad = round($cantidad - $tomar, 3);
            }
            if ($cantidad === 0.0) {
                return $partidas;
            }
        }

        $disponibleSinLote = $enteras ? floor($disponibleSinLote) : $disponibleSinLote;
        if ($cantidad > $disponibleSinLote) {
            $vendible = round($solicitado - $cantidad + $disponibleSinLote, 3);
            throw new RuntimeException(
                "Disponible para venta: {$vendible}; solicitado: {$solicitado}. Revisa el saldo y el vencimiento de los lotes."
            );
        }
        $partidas[] = ['lote_id' => null, 'fecha_vencimiento' => null, 'costo_unitario' => null, 'cantidad' => $cantidad];
        return $partidas;
    }

    public static function abrir(int $sucursal, int $usuario, array $par, int $envases, float $reserva): void
    {
        $origen = (int)$par['origen_id'];
        $destino = (int)$par['destino_id'];
        $factor = $par['factor'];
        $stock = self::stockBloqueado($sucursal, $origen);
        if ($stock < $envases + $reserva) {
            throw new RuntimeException('No hay suficientes unidades completas (' . $par['unidad_origen'] . ') en la sucursal del turno.');
        }
        $partidas = self::partidas(
            $sucursal, $origen, $envases, $stock, enteras: true
        );
        if (!Inventario::ajustarStock($sucursal, $origen, -$envases)) {
            throw new RuntimeException('Cambió la existencia de la presentación de origen. Revisa el carrito.');
        }
        Inventario::ajustarStock($sucursal, $destino, $envases * $factor);

        $ajuste = new AjusteInventario();
        $ajuste->sucursal_id = $sucursal;
        $ajuste->usuario_id = $usuario;
        $ajuste->fecha = date('Y-m-d H:i:s');
        $ajuste->motivo = 'Fraccionamiento para venta de ' . $par['unidad_origen'] . ' a ' . $par['unidad_destino'];
        $ajusteId = (int)$ajuste->crear()['id'];

        foreach ($partidas as $i => $partida) {
            $cantidad = (float)$partida['cantidad'];
            $loteOrigen = isset($partida['lote_id']) ? (int)$partida['lote_id'] : null;
            $costo = (float)($partida['costo_unitario'] ?? $par['costo_origen']);
            if ($loteOrigen !== null && !Inventario::ajustarStockLote($sucursal, $loteOrigen, -$cantidad)) {
                throw new RuntimeException('Cambió la existencia del lote de origen.');
            }

            $lote = new Lote();
            $lote->producto_id = $destino;
            $sinFechaDeRecepcion = $partida['fecha_vencimiento'] === null
                && str_starts_with($partida['codigo_lote'] ?? '', 'REC-');
            $lote->codigo_lote = ($sinFechaDeRecepcion ? 'REC-FRACC-' : 'FRACC-') . $ajusteId . '-' . ($i + 1);
            $lote->fecha_ingreso = date('Y-m-d');
            $lote->fecha_vencimiento = $partida['fecha_vencimiento'];
            $lote->costo_unitario = round($costo / $factor, 4);
            $loteDestino = (int)$lote->crear()['id'];
            $porciones = $cantidad * $factor;
            Inventario::ajustarStockLote($sucursal, $loteDestino, $porciones);

            foreach ([
                [$origen, $loteOrigen, -$cantidad, $costo],
                [$destino, $loteDestino, $porciones, $lote->costo_unitario],
            ] as [$producto, $loteId, $delta, $costoUnitario]) {
                $detalle = new AjusteDetalle();
                $detalle->ajuste_id = $ajusteId;
                $detalle->producto_id = $producto;
                $detalle->lote_id = $loteId;
                $detalle->cantidad = $delta;
                $detalle->crear();
                Inventario::registrarMovimiento([
                    'sucursal_id' => $sucursal, 'producto_id' => $producto, 'lote_id' => $loteId,
                    'tipo' => 'ajuste', 'referencia_tipo' => 'ajuste', 'referencia_id' => $ajusteId,
                    'signo' => $delta < 0 ? -1 : 1, 'cantidad' => abs($delta), 'costo_unitario' => $costoUnitario,
                ]);
            }
        }
    }
}
