<?php

namespace App\Support;

use App\Models\PagoPedidoCliente;
use App\Models\PedidoCliente;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PagosPedidosCliente
{
    public static function totalNeto(PedidoCliente $pedido): float
    {
        return round((float) $pedido->pagos()
            ->selectRaw("COALESCE(SUM(CASE WHEN tipo = 'devolucion' THEN -monto ELSE monto END), 0) as total")
            ->value('total'), 2);
    }

    public static function registrar(
        PedidoCliente $pedido,
        float $monto,
        User $usuario,
        string $tipo = 'abono',
        ?string $idempotencyKey = null,
    ): PagoPedidoCliente {
        return DB::transaction(function () use ($pedido, $monto, $usuario, $tipo, $idempotencyKey) {
            $pedido = PedidoCliente::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey !== null) {
                $pagoExistente = PagoPedidoCliente::where('idempotency_key', $idempotencyKey)->first();
                if ($pagoExistente) {
                    if ((int) $pagoExistente->pedido_cliente_id !== (int) $pedido->id
                        || round((float) $pagoExistente->monto, 2) !== round($monto, 2)
                        || $pagoExistente->tipo !== $tipo) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Este identificador ya se utilizó para otro pago.',
                        ]);
                    }

                    return $pagoExistente;
                }
            }

            if ($pedido->estado === 'cancelado') {
                throw ValidationException::withMessages(['monto' => 'No se pueden registrar pagos a un pedido cancelado.']);
            }

            $pagado = self::totalNeto($pedido);
            $restante = round((float) $pedido->total - $pagado, 2);
            if ($monto > $restante) {
                throw ValidationException::withMessages(['monto' => 'El pago no puede ser mayor al saldo del pedido.']);
            }

            $pago = $pedido->pagos()->create([
                'sucursal_id' => $pedido->sucursal_id,
                'fecha' => today()->toDateString(),
                'monto' => $monto,
                'tipo' => $tipo,
                'recibido_por' => $usuario->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            $pedido->anticipo = round($pagado + $monto, 2);
            $pedido->saldo = round($restante - $monto, 2);
            $pedido->save();

            return $pago;
        });
    }

    public static function cancelar(PedidoCliente $pedido, User $usuario): void
    {
        if ($pedido->estado === 'cancelado') {
            return;
        }

        $pagado = self::totalNeto($pedido);
        if ($pagado > 0) {
            $pedido->pagos()->create([
                'sucursal_id' => $pedido->sucursal_id,
                'fecha' => today()->toDateString(),
                'monto' => $pagado,
                'tipo' => 'devolucion',
                'recibido_por' => $usuario->id,
            ]);
        }

        $pedido->anticipo = 0;
        $pedido->saldo = 0;
        $pedido->estado = 'cancelado';
        $pedido->save();
    }
}
