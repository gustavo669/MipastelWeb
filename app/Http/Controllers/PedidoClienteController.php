<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PedidosDeSucursal;
use App\Models\PedidoCliente;
use App\Models\Precio;
use App\Support\PagosPedidosCliente;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PedidoClienteController extends Controller
{
    use PedidosDeSucursal;

    private function urlFoto(?string $nombre): ?string
    {
        return $nombre ? asset('storage/uploads/'.$nombre) : null;
    }

    /** Pedidos de cliente registrados en una fecha (por defecto hoy) de la sucursal del usuario. */
    public function listar(Request $request)
    {
        $sucursal = $this->sucursalDelUsuario($request);
        $fecha = $request->validate(['fecha' => ['nullable', 'date']])['fecha'] ?? today()->toDateString();

        $pedidos = PedidoCliente::where('sucursal_id', $sucursal->id)
            ->with('pagos')
            ->whereDate('fecha', $fecha)
            ->orderByDesc('fecha')->orderByDesc('id')
            ->get()
            ->map(fn (PedidoCliente $p) => [
                'id' => $p->id,
                'sucursal' => $sucursal->nombre,
                'tamano' => $p->tamano,
                'sabor' => $p->sabor,
                'cantidad' => $p->cantidad,
                'precio' => (float) $p->precio,
                'total' => (float) $p->total,
                'nombre_cliente' => $p->nombre_cliente,
                'telefono_cliente' => $p->telefono_cliente,
                'anticipo' => $p->pagado,
                'saldo' => $p->estado === 'cancelado' ? 0 : round((float) $p->total - $p->pagado, 2),
                'estado' => $p->estado,
                'fecha_entrega' => $p->fecha_entrega?->toDateString(),
                'vencido' => $p->estado === 'pendiente' && $p->fecha_entrega?->isBefore(today()),
                'color' => $p->color,
                'dedicatoria' => $p->dedicatoria,
                'detalles' => $p->detalles,
                'imagen' => $this->urlFoto($p->foto_path),
                'editable' => $this->esEditable($p),
                'acciones_vencido' => $p->estado !== 'cancelado'
                    && $p->fecha_entrega !== null
                    && $p->fecha_entrega->toDateString() < today()->toDateString(),
            ])->values();

        return response()->json(['pedidos' => $pedidos]);
    }

    /** Registra UN pedido de cliente (con foto opcional). Llega como multipart/form-data. */
    public function store(Request $request)
    {
        $sucursal = $this->sucursalDelUsuario($request);
        $idempotencyKey = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
        ])['idempotency_key'];

        $existente = PedidoCliente::where('idempotency_key', $idempotencyKey)->first();
        if ($existente) {
            if ((int) $existente->sucursal_id !== (int) $sucursal->id) {
                throw ValidationException::withMessages(['idempotency_key' => 'Este identificador ya se utilizó para otro pedido.']);
            }

            return response()->json(['success' => true, 'id' => $existente->id, 'message' => 'Pedido de cliente registrado'], 201);
        }

        $datos = $request->validate([
            'nombre_cliente' => ['required', 'string', 'max:150'],
            'telefono_cliente' => ['required', 'string', 'max:30'],
            'sabor' => ['required', 'string', 'max:100'],
            'sabor_personalizado' => ['nullable', 'string', 'max:100'],
            'tamano' => ['required', 'string', 'max:50'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
            'fecha_entrega' => ['required', 'date', 'after_or_equal:today'],
            'precio' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'anticipo' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:10000000'],
            'color' => ['nullable', 'string', 'max:50'],
            'dedicatoria' => ['nullable', 'string', 'max:500'],
            'detalles' => ['nullable', 'string', 'max:500'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'foto.image' => 'La foto debe ser una imagen (jpg, png o webp).',
            'foto.mimes' => 'La foto debe ser jpg, png o webp.',
            'foto.max' => 'La foto pesa más de 5 MB.',
            'foto.uploaded' => 'No se pudo subir la foto (puede ser demasiado grande).',
        ]);

        $esOtro = mb_strtolower($datos['sabor']) === 'otro';
        $tamanosPermitidos = [...self::TAMANOS_OTRO, ...self::TAMANOS_EXTRA_CLIENTE];

        if ($esOtro) {
            $saborReal = trim((string) ($datos['sabor_personalizado'] ?? ''));
            if ($saborReal === '') {
                throw ValidationException::withMessages(['sabor_personalizado' => 'Escribe el sabor personalizado.']);
            }
            $precioCatalogo = 0.0;
        } else {
            $saborReal = $datos['sabor'];
            $precioCatalogo = (float) Precio::where('sabor', $datos['sabor'])
                ->where('tamano', $datos['tamano'])->value('precio');
        }

        if ($precioCatalogo > 0) {
            // Precio del catálogo: siempre manda el del servidor
            $precio = $precioCatalogo;
        } else {
            // Sin precio en el catálogo (sabor "Otro", Boda o Quince Años): la tienda escribe el precio
            $precio = (float) ($datos['precio'] ?? 0);

            if (! in_array($datos['tamano'], $tamanosPermitidos, true)) {
                throw ValidationException::withMessages(['tamano' => 'Tamaño inválido.']);
            }
            if ($precio <= 0) {
                throw ValidationException::withMessages(['precio' => 'Escribe el precio manual para este pedido.']);
            }
        }

        $total = $precio * (int) $datos['cantidad'];
        $anticipo = (float) ($datos['anticipo'] ?? 0);
        if ($anticipo > $total) {
            throw ValidationException::withMessages(['anticipo' => 'El anticipo no puede ser mayor que el total del pedido.']);
        }

        $fotoNombre = null;
        if ($request->hasFile('foto')) {
            $archivo = $request->file('foto');
            $fotoNombre = now()->format('YmdHis').'_'.Str::random(6).'.'.$archivo->extension();
            $archivo->storeAs('uploads', $fotoNombre, 'public');
        }

        try {
            $pedido = DB::transaction(function () use ($sucursal, $datos, $saborReal, $esOtro, $precio, $total, $fotoNombre, $anticipo, $request, $idempotencyKey) {
                $pedido = PedidoCliente::create([
                    'sucursal_id' => $sucursal->id,
                    'fecha' => now(),
                    'sabor' => $saborReal,
                    'nombre_cliente' => $datos['nombre_cliente'],
                    'telefono_cliente' => $datos['telefono_cliente'],
                    'sabor_personalizado' => $esOtro ? $saborReal : null,
                    'tamano' => $datos['tamano'],
                    'cantidad' => $datos['cantidad'],
                    'precio' => $precio,
                    'anticipo' => 0,
                    'saldo' => $total,
                    'estado' => 'pendiente',
                    'fecha_entrega' => $datos['fecha_entrega'],
                    'color' => $datos['color'] ?? null,
                    'dedicatoria' => $datos['dedicatoria'] ?? null,
                    'detalles' => $datos['detalles'] ?? null,
                    'foto_path' => $fotoNombre,
                    'idempotency_key' => $idempotencyKey,
                ]);

                if ($anticipo > 0) {
                    PagosPedidosCliente::registrar($pedido, $anticipo, $request->user(), 'anticipo');
                }

                return $pedido;
            });
        } catch (\Throwable $e) {
            if ($fotoNombre) {
                Storage::disk('public')->delete('uploads/'.$fotoNombre); // no dejar fotos huérfanas
            }

            if ($e instanceof QueryException) {
                $existente = PedidoCliente::where('idempotency_key', $idempotencyKey)->first();
                if ($existente) {
                    if ((int) $existente->sucursal_id !== (int) $sucursal->id) {
                        throw ValidationException::withMessages(['idempotency_key' => 'Este identificador ya se utilizó para otro pedido.']);
                    }

                    return response()->json(['success' => true, 'id' => $existente->id, 'message' => 'Pedido de cliente registrado'], 201);
                }
            }

            throw $e;
        }

        return response()->json(['success' => true, 'id' => $pedido->id, 'message' => 'Pedido de cliente registrado'], 201);
    }

    public function update(Request $request, PedidoCliente $pedido)
    {
        $this->autorizar($request, $pedido);
        $pasado = $pedido->fecha_entrega !== null
            && $pedido->fecha_entrega->toDateString() < today()->toDateString();

        if ($pasado) {
            $datos = $request->validate([
                'estado' => ['required', 'in:entregado'],
            ]);

            $pedido = PedidoCliente::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
            $this->autorizar($request, $pedido);
            if ($pedido->estado === 'cancelado') {
                return response()->json([
                    'message' => 'Un pedido cancelado no se puede marcar como entregado.',
                ], 422);
            }

            $pedido->update(['estado' => $datos['estado']]);

            return response()->json(['success' => true, 'message' => 'Pedido marcado como entregado.']);
        }

        abort_unless($this->esEditable($pedido), 422, 'No se pueden editar pedidos con fecha de entrega pasada.');

        $datos = $request->validate([
            'nombre_cliente' => ['sometimes', 'required', 'string', 'max:150'],
            'telefono_cliente' => ['sometimes', 'required', 'string', 'max:30'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
            'estado' => ['sometimes', 'required', 'in:pendiente,entregado,cancelado'],
            'fecha_entrega' => ['required', 'date', 'after_or_equal:today'],
            'color' => ['nullable', 'string', 'max:50'],
            'dedicatoria' => ['nullable', 'string', 'max:500'],
            'detalles' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $pedido, $datos) {
            $pedido = PedidoCliente::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
            $this->autorizar($request, $pedido);

            $cantidad = (int) $datos['cantidad'];
            $total = $cantidad * (float) $pedido->precio;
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
                'nombre_cliente' => $datos['nombre_cliente'] ?? $pedido->nombre_cliente,
                'telefono_cliente' => $datos['telefono_cliente'] ?? $pedido->telefono_cliente,
                'cantidad' => $cantidad,
                'estado' => $estado,
                'anticipo' => $estado === 'cancelado' ? 0 : $pagado,
                'saldo' => $estado === 'cancelado' ? 0 : round($total - $pagado, 2),
                'fecha_entrega' => $datos['fecha_entrega'],
                'color' => array_key_exists('color', $datos) ? $datos['color'] : $pedido->color,
                'dedicatoria' => array_key_exists('dedicatoria', $datos) ? $datos['dedicatoria'] : $pedido->dedicatoria,
                'detalles' => array_key_exists('detalles', $datos) ? $datos['detalles'] : $pedido->detalles,
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Pedido actualizado correctamente']);
    }

    public function registrarPago(Request $request, PedidoCliente $pedido)
    {
        $this->autorizar($request, $pedido);
        $datos = $request->validate([
            'monto' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:10000000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        PagosPedidosCliente::registrar($pedido, (float) $datos['monto'], $request->user(), 'abono', $datos['idempotency_key']);

        return response()->json(['success' => true, 'message' => 'Pago registrado correctamente.']);
    }

    public function destroy(Request $request, PedidoCliente $pedido)
    {
        $this->autorizar($request, $pedido);
        abort_unless($this->esEditable($pedido), 422, 'No se pueden eliminar pedidos con fecha de entrega pasada.');
        abort_if($pedido->pagos()->exists(), 422, 'No se puede eliminar un pedido con movimientos de caja; cancélalo para registrar la devolución.');

        if ($pedido->foto_path) {
            Storage::disk('public')->delete('uploads/'.$pedido->foto_path);
        }
        $pedido->delete();

        return response()->json(['success' => true, 'message' => 'Pedido eliminado correctamente']);
    }
}
