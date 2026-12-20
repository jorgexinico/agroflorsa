<?php
namespace Models;

use Model\ActiveRecord;
use RuntimeException;

class FraccionamientoQuintal
{
    public const LIBRAS_POR_QUINTAL = 100;

    public static function presentaciones(int $sucursal): array
    {
        $candidatas = ActiveRecord::fetchRaw(
            "SELECT lb.id AS libra_id, qq.id AS quintal_id, qq.nombre,
                    lb.maneja_vencimiento AS libra_vencimiento,
                    qq.maneja_vencimiento AS quintal_vencimiento,
                    COALESCE(qq.precio_compra, 0) AS costo_quintal,
                    COALESCE(e.cantidad, 0) AS stock_quintal
             FROM productos lb
             JOIN unidades_medida ul ON ul.id = lb.unidad_id AND ul.abreviatura = 'lb'
             JOIN productos qq ON qq.nombre = lb.nombre AND qq.tipo = lb.tipo AND qq.activo = 1
                AND (qq.marca_id = lb.marca_id OR (qq.marca_id IS NULL AND lb.marca_id IS NULL))
                AND (qq.categoria_id = lb.categoria_id OR qq.categoria_id IS NULL OR lb.categoria_id IS NULL)
             JOIN unidades_medida uq ON uq.id = qq.unidad_id AND uq.abreviatura = 'qq'
             LEFT JOIN inventario_existencias_producto e ON e.producto_id = qq.id AND e.sucursal_id = :suc
             WHERE lb.activo = 1",
            [':suc' => $sucursal]
        );

        $libra = array_count_values(array_column($candidatas, 'libra_id'));
        $quintal = array_count_values(array_column($candidatas, 'quintal_id'));
        $pares = [];
        foreach ($candidatas as $par) {
            // Si el catálogo tiene más de una coincidencia, no se elige un producto arbitrariamente.
            if ($libra[$par['libra_id']] === 1 && $quintal[$par['quintal_id']] === 1) {
                $pares[$par['libra_id']] = $par;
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
        int $sucursal, int $producto, float $cantidad, float $stock, bool $vence, bool $enteras = false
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
            $recepcionRapida = str_starts_with($lote['codigo_lote'] ?? '', 'REC-');
            if (($fecha === null && $vence && !$recepcionRapida) || ($fecha !== null && $fecha < $hoy)) {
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
        if ($vence || $cantidad > $disponibleSinLote) {
            $vendible = round($solicitado - $cantidad + ($vence ? 0 : $disponibleSinLote), 3);
            throw new RuntimeException(
                "Disponible para venta: {$vendible}; solicitado: {$solicitado}. Revisa el saldo y el vencimiento de los lotes."
            );
        }
        $partidas[] = ['lote_id' => null, 'fecha_vencimiento' => null, 'costo_unitario' => null, 'cantidad' => $cantidad];
        return $partidas;
    }

    public static function abrir(int $sucursal, int $usuario, array $par, int $quintales, float $reserva): void
    {
        $origen = (int)$par['quintal_id'];
        $destino = (int)$par['libra_id'];
        $stock = self::stockBloqueado($sucursal, $origen);
        if ($stock < $quintales + $reserva) {
            throw new RuntimeException('No hay suficientes quintales enteros de ' . $par['nombre'] . ' en la sucursal del turno.');
        }
        $partidas = self::partidas(
            $sucursal, $origen, $quintales, $stock,
            (bool)$par['quintal_vencimiento'] || (bool)$par['libra_vencimiento'],
            true
        );
        if (!Inventario::ajustarStock($sucursal, $origen, -$quintales)) {
            throw new RuntimeException('Cambió la existencia de quintales. Revisa el carrito antes de volver a confirmar.');
        }
        Inventario::ajustarStock($sucursal, $destino, $quintales * self::LIBRAS_POR_QUINTAL);

        $ajuste = new AjusteInventario();
        $ajuste->sucursal_id = $sucursal;
        $ajuste->usuario_id = $usuario;
        $ajuste->fecha = date('Y-m-d H:i:s');
        $ajuste->motivo = 'Apertura de quintales para venta en libras';
        $ajusteId = (int)$ajuste->crear()['id'];

        foreach ($partidas as $i => $partida) {
            $cantidad = (float)$partida['cantidad'];
            $loteOrigen = isset($partida['lote_id']) ? (int)$partida['lote_id'] : null;
            $costo = (float)($partida['costo_unitario'] ?? $par['costo_quintal']);
            if ($loteOrigen !== null && !Inventario::ajustarStockLote($sucursal, $loteOrigen, -$cantidad)) {
                throw new RuntimeException('Cambió la existencia del lote de quintales.');
            }

            $lote = new Lote();
            $lote->producto_id = $destino;
            $sinFechaDeRecepcion = $partida['fecha_vencimiento'] === null
                && str_starts_with($partida['codigo_lote'] ?? '', 'REC-');
            $lote->codigo_lote = ($sinFechaDeRecepcion ? 'REC-FRACC-' : 'FRACC-') . $ajusteId . '-' . ($i + 1);
            $lote->fecha_ingreso = date('Y-m-d');
            $lote->fecha_vencimiento = $partida['fecha_vencimiento'];
            $lote->costo_unitario = round($costo / self::LIBRAS_POR_QUINTAL, 4);
            $loteDestino = (int)$lote->crear()['id'];
            $libras = $cantidad * self::LIBRAS_POR_QUINTAL;
            Inventario::ajustarStockLote($sucursal, $loteDestino, $libras);

            foreach ([
                [$origen, $loteOrigen, -$cantidad, $costo],
                [$destino, $loteDestino, $libras, $lote->costo_unitario],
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
