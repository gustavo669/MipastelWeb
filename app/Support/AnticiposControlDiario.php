<?php

namespace App\Support;

use App\Models\AnticipoPastel;
use App\Models\PagoPedidoCliente;

class AnticiposControlDiario
{
    /**
     * Obtiene movimientos de pago del día y conserva registros manuales históricos no asociados.
     *
     * @return array<int, array{no_orden: ?string, monto: float, cliente: ?string, telefono: ?string, estado: ?string, tipo: string, recibido_por: ?string}>
     */
    public static function para(int $sucursalId, string $fecha): array
    {
        $pagos = PagoPedidoCliente::with(['pedido', 'receptor'])
            ->where('sucursal_id', $sucursalId)
            ->whereDate('fecha', $fecha)
            ->orderBy('id')
            ->get();

        $numerosPedido = $pagos->pluck('pedido_cliente_id')->map(fn ($id) => (string) $id)->unique()->all();

        $automaticos = $pagos->map(fn (PagoPedidoCliente $pago) => [
            'no_orden' => (string) $pago->pedido_cliente_id,
            'monto' => $pago->tipo === 'devolucion' ? -(float) $pago->monto : (float) $pago->monto,
            'cliente' => $pago->pedido?->nombre_cliente,
            'telefono' => $pago->pedido?->telefono_cliente,
            'estado' => $pago->pedido?->estado,
            'tipo' => $pago->tipo,
            'recibido_por' => $pago->receptor?->email,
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
                'tipo' => 'anticipo',
                'recibido_por' => null,
            ]);

        return $automaticos->concat($manuales)->values()->all();
    }
}
