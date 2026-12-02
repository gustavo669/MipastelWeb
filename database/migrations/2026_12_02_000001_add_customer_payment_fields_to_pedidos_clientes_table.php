<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_clientes', function (Blueprint $table) {
            $table->string('nombre_cliente', 150)->nullable()->after('sabor');
            $table->string('telefono_cliente', 30)->nullable()->after('nombre_cliente');
            $table->decimal('anticipo', 10, 2)->default(0)->after('total');
            $table->decimal('saldo', 10, 2)->default(0)->after('anticipo');
            $table->string('estado', 20)->default('pendiente')->after('saldo');
        });

        \Illuminate\Support\Facades\DB::table('pedidos_clientes')
            ->update(['saldo' => \Illuminate\Support\Facades\DB::raw('total')]);
    }

    public function down(): void
    {
        Schema::table('pedidos_clientes', function (Blueprint $table) {
            $table->dropColumn(['nombre_cliente', 'telefono_cliente', 'anticipo', 'saldo', 'estado']);
        });
    }
};
