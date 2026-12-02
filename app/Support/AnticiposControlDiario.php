<?php

namespace App\Support;

use App\Models\AnticipoPastel;
use App\Models\PedidoCliente;

class AnticiposControlDiario
{
    /**
     * Obtiene anticipos de pedidos registrados en la fecha y conserva registros manuales históricos no asociados.
     *
     * @return array<int, array{no_orden: ?string, monto: float, cliente: ?string, telefono: ?string, estado: ?string}>
     */
    public static function para(int $sucursalId, string $fecha): array
    {
        $pedidos = PedidoCliente::where('sucursal_id', $sucursalId)
            ->whereDate('fecha', $fecha)
            ->where('anticipo', '>', 0)
            ->orderBy('id')
            ->get();

        $numerosPedido = $pedidos->pluck('id')->map(fn ($id) => (string) $id)->all();

        $automaticos = $pedidos->map(fn (PedidoCliente $pedido) => [
            'no_orden' => (string) $pedido->id,
            'monto' => (float) $pedido->anticipo,
            'cliente' => $pedido->nombre_cliente,
            'telefono' => $pedido->telefono_cliente,
            'estado' => $pedido->estado,
        ]);

        $manuales = AnticipoPastel::where('sucursal_id', $sucursalId)
            ->where('fecha', $fecha)
            ->orderBy('id')
            ->get()
            ->reject(function (AnticipoPastel $anticipo) use ($numerosPedido) {
                $numero = trim((string) $anticipo->no_orden);

                return ctype_digit($numero) && in_array((string) (int) $numero, $numerosPedido, true);
            })
            ->map(fn (AnticipoPastel $anticipo) => [
                'no_orden' => $anticipo->no_orden,
                'monto' => (float) $anticipo->monto,
                'cliente' => null,
                'telefono' => null,
                'estado' => null,
            ]);

        return $automaticos->concat($manuales)->values()->all();
    }
}
