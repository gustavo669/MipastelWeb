<?php

namespace App\Http\Controllers;

use App\Models\PedidoCliente;
use App\Models\PedidoNormal;
use App\Models\Precio;
use App\Models\Sucursal;
use App\Support\PagosPedidosCliente;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Panel de administración: el admin ve los pedidos de TODAS las sucursales,
 * filtra por fechas y sucursal, y puede editar o eliminar cualquier pedido.
 * (Las rutas de este controlador van dentro del grupo con middleware rol:admin.)
 */
class AdminPedidosController extends Controller
{
    public function index()
    {
        $hoy = today();

        return view('admin.index', [
            'sucursales' => Sucursal::orderBy('nombre')->get(['id', 'nombre']),
            // Sugerencias para el formulario de edición
            'sabores' => Precio::orderBy('id')->pluck('sabor')->unique()->values(),
            'tamanos' => Precio::orderBy('id')->pluck('tamano')->merge(['Boda', 'Quince Años'])->unique()->values(),
            // Atajos de fecha (semana de lunes a domingo), calculados con la zona horaria de la app
            'rangos' => [
                'hoy' => [$hoy->toDateString(), $hoy->toDateString()],
                'semana' => [
                    $hoy->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                    $hoy->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(),
                ],
                'mes' => [$hoy->copy()->startOfMonth()->toDateString(), $hoy->copy()->endOfMonth()->toDateString()],
            ],
            'hoy' => $hoy->toDateString(),
        ]);
    }

    /** Pedidos filtrados por fecha de REGISTRO y, opcionalmente, por sucursal. */
    private function filtrar(Request $request, string $modelo): Builder
    {
        $filtros = $request->validate([
            'fecha_inicio' => ['required', 'date'],
            'fecha_fin' => ['required', 'date', 'after_or_equal:fecha_inicio'],
            'sucursal_id' => ['nullable', 'integer', 'exists:sucursales,id'],
        ]);

        $relaciones = $modelo === PedidoCliente::class ? ['sucursal', 'pagos'] : ['sucursal'];

        return $modelo::with($relaciones)
            ->whereDate('fecha', '>=', $filtros['fecha_inicio'])
            ->whereDate('fecha', '<=', $filtros['fecha_fin'])
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->orderByDesc('fecha')->orderByDesc('id');
    }

    private function resumen($pedidos): array
    {
        return ['pedidos' => $pedidos->count(), 'ingresos' => round((float) $pedidos->sum('total'), 2)];
    }

    public function normales(Request $request)
    {
        $pedidos = $this->filtrar($request, PedidoNormal::class)->get();

        return response()->json([
            'pedidos' => $pedidos->map(fn (PedidoNormal $p) => [
                'id' => $p->id,
                'sucursal_id' => $p->sucursal_id,
                'sucursal' => $p->sucursal?->nombre,
                'sabor' => $p->sabor,
                'tamano' => $p->tamano,
                'cantidad' => $p->cantidad,
                'precio' => (float) $p->precio,
                'total' => (float) $p->total,
                'fecha' => $p->fecha?->format('Y-m-d H:i'),
                'fecha_entrega' => $p->fecha_entrega?->toDateString(),
                'detalles' => $p->detalles,
            ])->values(),
            'resumen' => $this->resumen($pedidos),
        ]);
    }

    public function clientes(Request $request)
    {
        $pedidos = $this->filtrar($request, PedidoCliente::class)->get();

        return response()->json([
            'pedidos' => $pedidos->map(fn (PedidoCliente $p) => [
                'id' => $p->id,
                'sucursal_id' => $p->sucursal_id,
                'sucursal' => $p->sucursal?->nombre,
                'sabor' => $p->sabor,
                'tamano' => $p->tamano,
                'cantidad' => $p->cantidad,
                'precio' => (float) $p->precio,
                'total' => (float) $p->total,
                'nombre_cliente' => $p->nombre_cliente,
                'telefono_cliente' => $p->telefono_cliente,
                'anticipo' => $p->pagado,
                'saldo' => $p->estado === 'cancelado' ? 0 : round((float) $p->total - $p->pagado, 2),
                'estado' => $p->estado,
                'fecha' => $p->fecha?->format('Y-m-d H:i'),
                'fecha_entrega' => $p->fecha_entrega?->toDateString(),
                'vencido' => $p->estado === 'pendiente' && $p->fecha_entrega?->isBefore(today()),
                'color' => $p->color,
                'dedicatoria' => $p->dedicatoria,
                'detalles' => $p->detalles,
                'imagen' => $p->foto_path ? asset('storage/uploads/'.$p->foto_path) : null,
            ])->values(),
            'resumen' => $this->resumen($pedidos),
        ]);
    }

    public function cerrarVencidos()
    {
        $datos = request()->validate([
            'dias' => ['sometimes', 'integer', 'min:1', 'max:3650'],
        ]);
        $dias = (int) ($datos['dias'] ?? 7);
        $limite = today()->subDays($dias);

        $resultado = DB::transaction(function () use ($limite) {
            $pedidos = PedidoCliente::with('pagos')->where('estado', 'pendiente')
                ->whereDate('fecha_entrega', '<', $limite->toDateString())
                ->lockForUpdate()
                ->get();

            $entregados = 0;
            $pendientesRevision = 0;
            foreach ($pedidos as $pedido) {
                $pagado = PagosPedidosCliente::totalNeto($pedido);
                $saldo = round((float) $pedido->total - $pagado, 2);
                if ($saldo <= 0) {
                    $pedido->update([
                        'estado' => 'entregado',
                        'anticipo' => $pagado,
                        'saldo' => 0,
                    ]);
                    $entregados++;
                } else {
                    $pendientesRevision++;
                }
            }

            return [
                'cerrados' => $entregados,
                'entregados' => $entregados,
                'pendientes_revision' => $pendientesRevision,
                'total' => $pedidos->count(),
            ];
        });

        return response()->json([
            'success' => true,
            ...$resultado,
            'message' => "Se marcaron {$resultado['entregados']} pedidos sin saldo como entregados. {$resultado['pendientes_revision']} pedidos con saldo quedaron pendientes para revisión.",
        ]);
    }

    public function vistaPreviaVencidos(Request $request)
    {
        $datos = $request->validate([
            'dias' => ['sometimes', 'integer', 'min:1', 'max:3650'],
        ]);
        $dias = (int) ($datos['dias'] ?? 7);
        $limite = today()->subDays($dias);

        $pedidos = PedidoCliente::with(['sucursal', 'pagos'])
            ->where('estado', 'pendiente')
            ->whereDate('fecha_entrega', '<', $limite->toDateString())
            ->get();

        $porSucursal = [];
        $entregados = 0;
        $pendientesRevision = 0;
        foreach ($pedidos as $pedido) {
            $pagado = PagosPedidosCliente::totalNeto($pedido);
            $saldo = round((float) $pedido->total - $pagado, 2);
            $accion = $saldo <= 0 ? 'entregado' : 'revision';
            if ($accion === 'entregado') {
                $entregados++;
            } else {
                $pendientesRevision++;
            }

            $nombre = $pedido->sucursal?->nombre ?? 'Sin sucursal';
            $porSucursal[$nombre] ??= ['entregados' => 0, 'revision' => 0];
            $porSucursal[$nombre][$accion === 'entregado' ? 'entregados' : 'revision']++;
        }
        ksort($porSucursal);

        return response()->json([
            'dias' => $dias,
            'limite' => $limite->toDateString(),
            'total' => $pedidos->count(),
            'entregados' => $entregados,
            'pendientes_revision' => $pendientesRevision,
            'por_sucursal' => collect($porSucursal)->map(fn ($cantidades, $nombre) => [
                'sucursal' => $nombre,
                ...$cantidades,
            ])->values(),
        ]);
    }

    private function reglasPedido(): array
    {
        return [
            'sabor' => ['required', 'string', 'max:100'],
            'tamano' => ['required', 'string', 'max:50'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
            'precio' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'sucursal_id' => ['required', 'integer', 'exists:sucursales,id'],
            'fecha_entrega' => ['nullable', 'date'],
            'detalles' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function updateNormal(Request $request, PedidoNormal $pedido)
    {
        $datos = $request->validate($this->reglasPedido());

        $pedido->update([
            'sabor' => $datos['sabor'],
            // si el pedido era de sabor personalizado, sigue marcado como tal con el nuevo nombre
            'sabor_personalizado' => $pedido->sabor_personalizado !== null ? $datos['sabor'] : null,
            'tamano' => $datos['tamano'],
            'cantidad' => $datos['cantidad'],
            'precio' => $datos['precio'],
            'sucursal_id' => $datos['sucursal_id'],
            'fecha_entrega' => $datos['fecha_entrega'] ?? null,
            'detalles' => $datos['detalles'] ?? null,
        ]);

        return response()->json(['success' => true, 'message' => 'Pedido actualizado correctamente']);
    }

    public function destroyNormal(PedidoNormal $pedido)
    {
        $pedido->delete();

        return response()->json(['success' => true, 'message' => "Pedido #{$pedido->id} eliminado correctamente"]);
    }

    public function updateCliente(Request $request, PedidoCliente $pedido)
    {
        $datos = $request->validate($this->reglasPedido() + [
            'nombre_cliente' => ['nullable', 'string', 'max:150'],
            'telefono_cliente' => ['nullable', 'string', 'max:30'],
            'estado' => ['nullable', 'in:pendiente,entregado,cancelado'],
            'color' => ['nullable', 'string', 'max:50'],
            'dedicatoria' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $pedido, $datos) {
            $pedido = PedidoCliente::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
            $total = (int) $datos['cantidad'] * (float) $datos['precio'];
            $estado = $datos['estado'] ?? $pedido->estado;

            if ($pedido->estado === 'cancelado' && $estado !== 'cancelado') {
                throw ValidationException::withMessages(['estado' => 'Un pedido cancelado no se puede reactivar.']);
            }
            if ($estado !== 'cancelado' && PagosPedidosCliente::totalNeto($pedido) > $total) {
                throw ValidationException::withMessages(['cantidad' => 'El total del pedido no puede ser menor que los pagos recibidos.']);
            }
            if ($estado === 'cancelado') {
                PagosPedidosCliente::cancelar($pedido, $request->user());
            }

            $pagado = PagosPedidosCliente::totalNeto($pedido);
            $pedido->update([
                'sabor' => $datos['sabor'],
                'sabor_personalizado' => $pedido->sabor_personalizado !== null ? $datos['sabor'] : null,
                'tamano' => $datos['tamano'],
                'cantidad' => $datos['cantidad'],
                'precio' => $datos['precio'],
                'nombre_cliente' => $datos['nombre_cliente'] ?? $pedido->nombre_cliente,
                'telefono_cliente' => $datos['telefono_cliente'] ?? $pedido->telefono_cliente,
                'estado' => $estado,
                'anticipo' => $estado === 'cancelado' ? 0 : $pagado,
                'saldo' => $estado === 'cancelado' ? 0 : round($total - $pagado, 2),
                'sucursal_id' => $datos['sucursal_id'],
                'fecha_entrega' => $datos['fecha_entrega'] ?? null,
                'color' => $datos['color'] ?? null,
                'dedicatoria' => $datos['dedicatoria'] ?? null,
                'detalles' => $datos['detalles'] ?? null,
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Pedido actualizado correctamente']);
    }

    public function registrarPago(Request $request, PedidoCliente $pedido)
    {
        $datos = $request->validate([
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:10000000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        PagosPedidosCliente::registrar($pedido, (float) $datos['monto'], $request->user(), 'abono', $datos['idempotency_key']);

        return response()->json(['success' => true, 'message' => 'Pago registrado correctamente.']);
    }

    public function destroyCliente(PedidoCliente $pedido)
    {
        abort_if($pedido->pagos()->exists(), 422, 'No se puede eliminar un pedido con movimientos de caja; cancélalo para registrar la devolución.');

        if ($pedido->foto_path) {
            Storage::disk('public')->delete('uploads/'.$pedido->foto_path);
        }
        $pedido->delete();

        return response()->json(['success' => true, 'message' => "Pedido #{$pedido->id} eliminado correctamente"]);
    }
}
