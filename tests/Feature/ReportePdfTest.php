<?php

namespace Tests\Feature;

use App\Models\PedidoCliente;
use App\Models\Sucursal;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ReportePdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_pedidos_cancelados_no_aparecen_en_produccion_ni_ventas(): void
    {
        $sucursal = Sucursal::create(['nombre' => 'Jutiapa 1']);
        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@mipastel.test',
            'password' => 'clave-de-prueba',
            'rol' => 'admin',
        ]);
        $pedidoActivo = $this->pedido($sucursal, 'pendiente');
        $pedidoCancelado = $this->pedido($sucursal, 'cancelado');

        $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->twice()->andReturnSelf();
        $pdf->shouldReceive('stream')->twice()->andReturn(response('PDF'));
        Pdf::shouldReceive('loadView')->twice()
            ->withArgs(function (string $vista, array $datos) use ($pedidoActivo, $pedidoCancelado) {
                $this->assertContains($vista, ['reportes.produccion', 'reportes.ventas']);
                $this->assertSame([$pedidoActivo->id], array_column($datos['filasClientes'], 'id'));
                $this->assertNotContains($pedidoCancelado->id, array_column($datos['filasClientes'], 'id'));

                return true;
            })
            ->andReturn($pdf);

        $filtros = http_build_query([
            'fecha_inicio' => today()->toDateString(),
            'fecha_fin' => today()->toDateString(),
        ]);

        $this->actingAs($admin)->get("/admin/reportes/produccion?{$filtros}")->assertOk();
        $this->actingAs($admin)->get("/admin/reportes/ventas?{$filtros}")->assertOk();
    }

    private function pedido(Sucursal $sucursal, string $estado): PedidoCliente
    {
        return PedidoCliente::create([
            'sucursal_id' => $sucursal->id,
            'fecha' => now(),
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 1,
            'precio' => 125,
            'saldo' => 125,
            'estado' => $estado,
        ]);
    }
}
