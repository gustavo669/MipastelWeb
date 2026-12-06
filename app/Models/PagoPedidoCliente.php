<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PagoPedidoCliente extends Model
{
    protected $table = 'pagos_pedidos_clientes';

    public $timestamps = false;

    protected $fillable = ['pedido_cliente_id', 'sucursal_id', 'fecha', 'monto', 'tipo', 'recibido_por', 'idempotency_key'];

    protected $casts = ['fecha' => 'date', 'monto' => 'decimal:2'];

    public function pedido()
    {
        return $this->belongsTo(PedidoCliente::class, 'pedido_cliente_id');
    }

    public function receptor()
    {
        return $this->belongsTo(User::class, 'recibido_por');
    }
}
