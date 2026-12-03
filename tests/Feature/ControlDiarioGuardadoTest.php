<?php

namespace Tests\Feature;

use App\Models\ControlInventario;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ControlDiarioGuardadoTest extends TestCase
{
    use RefreshDatabase;

    public function test_al_guardar_se_deja_el_mensaje_de_confirmacion_para_la_siguiente_pagina(): void
    {
        $sucursal = Sucursal::create(['nombre' => 'Jutiapa 1']);
        $usuario = User::create([
            'name' => 'Tienda', 'email' => 'tienda@mipastel.test', 'password' => 'clave-de-prueba-1',
            'rol' => 'sucursal', 'sucursal_id' => $sucursal->id,
        ]);
        $producto = Producto::create(['numero_orden' => 1, 'categoria' => 'pastel', 'nombre' => 'FRESAS MEDIANO', 'precio' => 125, 'activo' => true]);

        // Igual que el celular: petición con "Accept: application/json" (el JavaScript de la página)
        $this->actingAs($usuario)->post('/control-diario', [
            'fecha' => today()->toDateString(),
            'conteos' => [$producto->id => ['inv_inicial' => 10, 'envio' => 5, 'pasteles_porcion' => 0, 'gastos_familia' => 0, 'mal_estado' => 0, 'inv_final' => 8]],
        ], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertRedirect()
            ->assertSessionHas('ok', 'Control diario guardado.');

        $this->assertSame(1, ControlInventario::where('sucursal_id', $sucursal->id)->count());

        // y la página siguiente muestra la confirmación y la fila "Última captura"
        $this->actingAs($usuario)->get('/control-diario?fecha=' . today()->toDateString())
            ->assertOk()
            ->assertSee('Última captura de esta fecha', false);
    }
}
