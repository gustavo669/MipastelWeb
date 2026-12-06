<?php

namespace Tests\Feature;

use App\Models\ControlInventario;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ControlDiarioReglasTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;

    private User $tienda;

    private User $admin;

    private Producto $activo;

    private Producto $inactivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sucursal = Sucursal::create(['nombre' => 'Jutiapa 1']);
        $this->tienda = User::create([
            'name' => 'Tienda', 'email' => 'tienda@mipastel.test', 'password' => 'clave-de-prueba',
            'rol' => 'sucursal', 'sucursal_id' => $this->sucursal->id,
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@mipastel.test', 'password' => 'clave-de-prueba', 'rol' => 'admin',
        ]);
        $this->activo = Producto::create(['numero_orden' => 1, 'categoria' => 'pastel', 'nombre' => 'FRESAS MEDIANO', 'precio' => 125, 'activo' => true]);
        $this->inactivo = Producto::create(['numero_orden' => 2, 'categoria' => 'pastel', 'nombre' => 'DESCONTINUADO', 'precio' => 90, 'activo' => false]);
    }

    private function conteo(int $inicial, int $envio, int $final, int $porcion = 0, int $familia = 0, int $malEstado = 0): array
    {
        return [$this->activo->id => [
            'inv_inicial' => $inicial, 'envio' => $envio, 'pasteles_porcion' => $porcion,
            'gastos_familia' => $familia, 'mal_estado' => $malEstado, 'inv_final' => $final,
        ]];
    }

    public function test_no_acepta_inventario_final_mayor_a_lo_que_habia(): void
    {
        $this->actingAs($this->tienda)
            ->post('/control-diario', ['fecha' => today()->toDateString(), 'conteos' => $this->conteo(5, 0, 20)])
            ->assertSessionHasErrors("conteos.{$this->activo->id}.inv_final");

        $this->assertSame(0, ControlInventario::count(), 'No debe guardarse nada si hay incoherencias.');
    }

    public function test_un_inventario_cuadrado_si_se_guarda_y_calcula_lo_vendido(): void
    {
        $this->actingAs($this->tienda)
            ->post('/control-diario', ['fecha' => today()->toDateString(), 'conteos' => $this->conteo(10, 5, 4, 1, 1, 1)])
            ->assertSessionHasNoErrors();

        $this->assertSame(8, ControlInventario::firstOrFail()->vendido); // 10 + 5 - 1 - 1 - 1 - 4
    }

    public function test_no_se_puede_guardar_una_fecha_futura(): void
    {
        foreach ([$this->tienda, $this->admin] as $usuario) {
            $this->actingAs($usuario)
                ->post('/control-diario', ['fecha' => today()->addDay()->toDateString(), 'sucursal_id' => $this->sucursal->id, 'conteos' => $this->conteo(5, 0, 5)])
                ->assertSessionHasErrors('fecha');
        }
    }

    public function test_una_sucursal_no_puede_corregir_fechas_muy_viejas_pero_el_admin_si(): void
    {
        $vieja = today()->subDays((int) config('mipastel.control_dias_atras') + 5)->toDateString();

        $this->actingAs($this->tienda)
            ->post('/control-diario', ['fecha' => $vieja, 'conteos' => $this->conteo(5, 0, 5)])
            ->assertSessionHasErrors('fecha');

        $this->actingAs($this->admin)
            ->post('/control-diario', ['fecha' => $vieja, 'sucursal_id' => $this->sucursal->id, 'conteos' => $this->conteo(5, 0, 5)])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, ControlInventario::where('fecha', $vieja)->count());
    }

    public function test_corregir_un_dia_no_borra_los_datos_de_productos_ya_desactivados(): void
    {
        $dia = today()->subDays(2)->toDateString();
        ControlInventario::create([
            'sucursal_id' => $this->sucursal->id, 'fecha' => $dia, 'producto_id' => $this->inactivo->id,
            'inv_inicial' => 10, 'envio' => 5, 'pasteles_porcion' => 0, 'gastos_familia' => 0, 'mal_estado' => 0, 'inv_final' => 4,
        ]);

        $this->actingAs($this->tienda)
            ->post('/control-diario', ['fecha' => $dia, 'conteos' => $this->conteo(5, 0, 5)])
            ->assertSessionHasNoErrors();

        $conservado = ControlInventario::where('producto_id', $this->inactivo->id)->where('fecha', $dia)->firstOrFail();
        $this->assertSame([10, 5, 4], [$conservado->inv_inicial, $conservado->envio, $conservado->inv_final]);
    }

    public function test_los_mensajes_de_validacion_salen_en_espanol_y_no_como_claves(): void
    {
        $respuesta = $this->actingAs($this->tienda)->postJson('/pedidos/normales', [
            'sabor' => 'Fresas', 'tamano' => 'Mediano', 'cantidad' => 0, 'fecha_entrega' => '2020-01-01',
            'idempotency_key' => '08ab8fe6-3a4e-4f92-b0fc-b94ec845c220',
        ]);

        $respuesta->assertStatus(422);
        $mensajes = json_encode($respuesta->json('errors'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('validation.', $mensajes);
        $this->assertStringContainsString('La cantidad debe ser al menos 1', $mensajes);
    }
}
