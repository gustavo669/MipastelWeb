<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PedidoCliente extends Model
{
    protected $table = 'pedidos_clientes';

    public $timestamps = false;

    protected $fillable = ['color', 'sabor', 'tamano', 'cantidad', 'precio', 'sucursal_id', 'fecha',
        'dedicatoria', 'detalles', 'sabor_personalizado', 'foto_path', 'fecha_entrega',
        'nombre_cliente', 'telefono_cliente', 'anticipo', 'saldo', 'estado', 'idempotency_key'];

    protected $casts = ['fecha' => 'datetime', 'fecha_entrega' => 'datetime'];

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function pagos()
    {
        return $this->hasMany(PagoPedidoCliente::class, 'pedido_cliente_id');
    }

    public function getPagadoAttribute(): float
    {
        return round((float) $this->pagos->sum(
            fn (PagoPedidoCliente $pago) => $pago->tipo === 'devolucion' ? -(float) $pago->monto : (float) $pago->monto
        ), 2);
    }
}
