<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagos_pedidos_clientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_cliente_id')->constrained('pedidos_clientes');
            $table->foreignId('sucursal_id')->constrained('sucursales');
            $table->date('fecha');
            $table->decimal('monto', 10, 2);
            $table->string('tipo', 20);
            $table->foreignId('recibido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['sucursal_id', 'fecha']);
        });

        DB::table('pedidos_clientes')
            ->where('anticipo', '>', 0)
            ->orderBy('id')
            ->each(function (object $pedido) {
                DB::table('pagos_pedidos_clientes')->insert([
                    'pedido_cliente_id' => $pedido->id,
                    'sucursal_id' => $pedido->sucursal_id,
                    'fecha' => substr($pedido->fecha, 0, 10),
                    'monto' => $pedido->anticipo,
                    'tipo' => 'anticipo',
                    'recibido_por' => null,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_pedidos_clientes');
    }
};
