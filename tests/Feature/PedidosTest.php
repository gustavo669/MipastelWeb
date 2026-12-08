<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\PedidoCliente;
use App\Models\PedidoNormal;
use App\Models\Precio;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\AnticiposControlDiario;
use App\Support\PagosPedidosCliente;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PedidosTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $jutiapa;

    private Sucursal $progreso;

    private User $tiendaJutiapa;

    private User $tiendaProgreso;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jutiapa = Sucursal::create(['nombre' => 'Jutiapa 1']);
        $this->progreso = Sucursal::create(['nombre' => 'Progreso']);

        $this->tiendaJutiapa = $this->usuario('jutiapa@mipastel.test', 'sucursal', $this->jutiapa);
        $this->tiendaProgreso = $this->usuario('progreso@mipastel.test', 'sucursal', $this->progreso);
        $this->admin = $this->usuario('admin@mipastel.test', 'admin');

        Precio::create(['sabor' => 'Fresas', 'tamano' => 'Mediano', 'precio' => 125]);
    }

    private function usuario(string $correo, string $rol, ?Sucursal $sucursal = null): User
    {
        return User::create([
            'name' => $correo,
            'email' => $correo,
            'password' => 'clave-de-prueba',
            'rol' => $rol,
            'sucursal_id' => $sucursal?->id,
        ]);
    }

    private function pedido(Sucursal $sucursal, ?string $entrega = null): PedidoNormal
    {
        return PedidoNormal::create([
            'sucursal_id' => $sucursal->id,
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 2,
            'precio' => 125,
            'fecha' => now(),
            'fecha_entrega' => $entrega ?? today()->addDay()->toDateString(),
        ]);
    }

    private function pedidoCliente(Sucursal $sucursal, ?string $entrega = null): PedidoCliente
    {
        return PedidoCliente::create([
            'sucursal_id' => $sucursal->id,
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 2,
            'precio' => 125,
            'saldo' => 250,
            'fecha' => now(),
            'fecha_entrega' => $entrega ?? today()->addDay()->toDateString(),
        ]);
    }

    public function test_la_zona_horaria_es_guatemala(): void
    {
        $this->assertSame('America/Guatemala', config('app.timezone'));
    }

    public function test_sin_sesion_se_redirige_al_login(): void
    {
        $this->get('/pedidos')->assertRedirect('/login');
        $this->postJson('/pedidos/normales', [])->assertUnauthorized();
    }

    public function test_login_muestra_mensaje_de_sesion_vencida_y_regresa_al_pedido(): void
    {
        $this->get('/login?sesion_vencida=1')
            ->assertOk()
            ->assertSee('Tu sesión venció, vuelve a iniciar sesión.');

        $this->post('/login', [
            'email' => $this->tiendaJutiapa->email,
            'password' => 'clave-de-prueba',
            'return_to' => '/pedidos',
        ])->assertRedirect('/pedidos');
    }

    public function test_login_no_acepta_redirecciones_externas(): void
    {
        $this->post('/login', [
            'email' => $this->tiendaJutiapa->email,
            'password' => 'clave-de-prueba',
            'return_to' => 'https://ejemplo-malicioso.test/pedidos',
        ])->assertRedirect('/dashboard');
    }

    public function test_el_precio_sale_del_catalogo_y_no_de_lo_que_manda_el_navegador(): void
    {
        $clave = '79d0f1ba-81ea-4f3f-b644-1f379c546b9a';
        $datos = [
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 2,
            'fecha_entrega' => today()->addDay()->toDateString(),
            'precio' => 1, // intento de abaratar el pedido
            'idempotency_key' => $clave,
        ];
        $creado = $this->actingAs($this->tiendaJutiapa)->postJson('/pedidos/normales', $datos)->assertCreated();
        $this->postJson('/pedidos/normales', $datos)
            ->assertCreated()
            ->assertJsonPath('id', $creado->json('id'));

        $pedido = PedidoNormal::firstOrFail();
        $this->assertEquals(125, $pedido->precio);
        $this->assertEquals(250, $pedido->fresh()->total);
        $this->assertSame(1, PedidoNormal::count());
    }

    public function test_una_tienda_siempre_registra_en_su_propia_sucursal(): void
    {
        $this->actingAs($this->tiendaJutiapa)->postJson('/pedidos/normales', [
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 1,
            'fecha_entrega' => today()->toDateString(),
            'idempotency_key' => '39910c48-e05e-497c-8938-bbf320620ac3',
            'sucursal_id' => $this->progreso->id, // intento de registrar en otra tienda
        ])->assertCreated();

        $this->assertSame($this->jutiapa->id, PedidoNormal::firstOrFail()->sucursal_id);
    }

    public function test_el_pedido_de_otra_sucursal_no_se_puede_editar_ni_borrar(): void
    {
        $ajeno = $this->pedido($this->progreso);

        $this->actingAs($this->tiendaJutiapa)
            ->putJson("/pedidos/normales/{$ajeno->id}", [
                'cantidad' => 9,
                'fecha_entrega' => today()->addDay()->toDateString(),
            ])->assertForbidden();

        $this->actingAs($this->tiendaJutiapa)
            ->deleteJson("/pedidos/normales/{$ajeno->id}")->assertForbidden();

        $this->assertDatabaseHas('pedidos_normales', ['id' => $ajeno->id, 'cantidad' => 2]);
    }

    public function test_el_listado_solo_trae_pedidos_de_la_sucursal_del_usuario(): void
    {
        $this->pedido($this->jutiapa);
        $this->pedido($this->progreso);

        $respuesta = $this->actingAs($this->tiendaJutiapa)->getJson('/pedidos/normales');

        $respuesta->assertOk()->assertJsonCount(1, 'pedidos');
    }

    public function test_un_pedido_con_entrega_pasada_no_se_puede_editar(): void
    {
        $viejo = $this->pedido($this->jutiapa, today()->subDay()->toDateString());

        $this->actingAs($this->tiendaJutiapa)
            ->putJson("/pedidos/normales/{$viejo->id}", [
                'cantidad' => 5,
                'fecha_entrega' => today()->toDateString(),
            ])->assertStatus(422);
    }

    public function test_no_se_acepta_fecha_de_entrega_anterior_a_hoy(): void
    {
        $this->actingAs($this->tiendaJutiapa)->postJson('/pedidos/normales', [
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 1,
            'fecha_entrega' => today()->subDay()->toDateString(),
            'idempotency_key' => '440f2078-9764-4372-9dd2-4c56830fa42e',
        ])->assertStatus(422)->assertJsonValidationErrors('fecha_entrega');
    }

    public function test_pedido_de_cliente_con_sabor_otro_exige_precio_manual(): void
    {
        $this->actingAs($this->tiendaJutiapa)->postJson('/pedidos/clientes', [
            'nombre_cliente' => 'Ana López',
            'telefono_cliente' => '5555-0101',
            'sabor' => 'Otro',
            'sabor_personalizado' => 'Maracuyá',
            'tamano' => 'Grande',
            'cantidad' => 1,
            'fecha_entrega' => today()->addDay()->toDateString(),
            'idempotency_key' => '7721e2fb-f07e-4e31-b39f-b84591fe9932',
        ])->assertStatus(422)->assertJsonValidationErrors('precio');

        $datos = [
            'nombre_cliente' => 'Ana López',
            'telefono_cliente' => '5555-0101',
            'sabor' => 'Otro',
            'sabor_personalizado' => 'Maracuyá',
            'tamano' => 'Grande',
            'cantidad' => 1,
            'precio' => 200,
            'fecha_entrega' => today()->addDay()->toDateString(),
            'idempotency_key' => '7721e2fb-f07e-4e31-b39f-b84591fe9932',
        ];
        $creado = $this->actingAs($this->tiendaJutiapa)->postJson('/pedidos/clientes', $datos)->assertCreated();
        $this->postJson('/pedidos/clientes', $datos)
            ->assertCreated()
            ->assertJsonPath('id', $creado->json('id'));

        $this->assertSame(1, PedidoCliente::count());
    }

    public function test_pedido_cliente_registra_pagos_por_fecha_y_actualiza_el_saldo_sin_editar_movimientos(): void
    {
        $datosPedido = [
            'nombre_cliente' => 'Ana López',
            'telefono_cliente' => '5555-0101',
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 2,
            'anticipo' => 50,
            'fecha_entrega' => today()->addDay()->toDateString(),
            'idempotency_key' => '89392a0b-5562-4fd8-8758-51f8eabec78f',
        ];
        $creado = $this->actingAs($this->tiendaJutiapa)->postJson('/pedidos/clientes', $datosPedido)->assertCreated();
        $this->postJson('/pedidos/clientes', $datosPedido)
            ->assertCreated()
            ->assertJsonPath('id', $creado->json('id'));

        $pedido = PedidoCliente::firstOrFail();
        $this->assertSame('pendiente', $pedido->estado);
        $this->assertEquals(250, $pedido->total);
        $this->assertEquals(50, $pedido->anticipo);
        $this->assertEquals(200, $pedido->saldo);
        $this->assertDatabaseHas('pagos_pedidos_clientes', [
            'pedido_cliente_id' => $pedido->id,
            'monto' => 50,
            'tipo' => 'anticipo',
            'recibido_por' => $this->tiendaJutiapa->id,
        ]);
        $this->assertSame(1, $pedido->pagos()->count());
        $this->assertSame(today()->toDateString(), $pedido->pagos()->firstOrFail()->fecha->toDateString());

        $this->putJson("/pedidos/clientes/{$pedido->id}", [
            'nombre_cliente' => 'Ana López',
            'telefono_cliente' => '5555-0101',
            'cantidad' => 3,
            'estado' => 'entregado',
            'fecha_entrega' => today()->addDay()->toDateString(),
        ])->assertOk();

        $pedido->refresh();
        $this->assertEquals(375, $pedido->total);
        $this->assertEquals(325, $pedido->saldo);
        $this->assertSame('entregado', $pedido->estado);
        $this->assertSame(1, $pedido->pagos()->count());

        $idempotencyKey = '9b9905e6-3533-4ba4-a809-2ebc5a963303';
        $this->actingAs($this->tiendaJutiapa)
            ->postJson("/pedidos/clientes/{$pedido->id}/pagos", ['monto' => 25])
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->actingAs($this->tiendaJutiapa)
            ->postJson("/pedidos/clientes/{$pedido->id}/pagos", [
                'monto' => 25,
                'idempotency_key' => $idempotencyKey,
            ])
            ->assertOk();
        $this->postJson("/pedidos/clientes/{$pedido->id}/pagos", [
            'monto' => 30,
            'idempotency_key' => $idempotencyKey,
        ])->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->postJson("/pedidos/clientes/{$pedido->id}/pagos", [
            'monto' => 25,
            'idempotency_key' => $idempotencyKey,
        ])->assertOk();
        $this->assertEquals(75, $pedido->fresh()->anticipo);
        $this->assertEquals(300, $pedido->fresh()->saldo);

        $this->actingAs($this->tiendaJutiapa)
            ->postJson("/pedidos/clientes/{$pedido->id}/pagos", [
                'monto' => 301,
                'idempotency_key' => 'bc7d3816-fcc8-4ed1-bf30-1cc79fb7bf1e',
            ])
            ->assertStatus(422)->assertJsonValidationErrors('monto');
        $this->assertSame(2, $pedido->pagos()->count());
    }

    public function test_un_pago_tardio_se_registra_en_su_fecha_y_cancelar_devuelve_lo_recibido(): void
    {
        $pedido = $this->pedidoCliente($this->jutiapa);
        $pedido->update(['fecha' => today()->subDay()]);

        $this->actingAs($this->tiendaJutiapa)
            ->postJson("/pedidos/clientes/{$pedido->id}/pagos", [
                'monto' => 40,
                'idempotency_key' => '6f7655b6-a77d-4c8f-a0b8-0990cb25ac04',
            ])
            ->assertOk();

        $this->assertCount(0, AnticiposControlDiario::para(
            $this->jutiapa->id,
            today()->subDay()->toDateString(),
        ));
        $movimientosHoy = AnticiposControlDiario::para($this->jutiapa->id, today()->toDateString());
        $this->assertCount(1, $movimientosHoy);
        $this->assertSame('abono', $movimientosHoy[0]['tipo']);
        $this->assertEquals(40, $movimientosHoy[0]['monto']);
        $this->assertSame($this->tiendaJutiapa->email, $movimientosHoy[0]['recibido_por']);

        $this->travelTo(today()->addDay());
        $this->putJson("/pedidos/clientes/{$pedido->id}", [
            'cantidad' => 2,
            'estado' => 'cancelado',
            'fecha_entrega' => today()->addDay()->toDateString(),
        ])->assertOk();

        $this->assertDatabaseHas('pagos_pedidos_clientes', [
            'pedido_cliente_id' => $pedido->id,
            'monto' => 40,
            'tipo' => 'devolucion',
            'recibido_por' => $this->tiendaJutiapa->id,
        ]);
        $this->assertSame(today()->toDateString(), $pedido->pagos()->where('tipo', 'devolucion')->firstOrFail()->fecha->toDateString());
        $this->assertSame('cancelado', $pedido->fresh()->estado);
        $this->assertEquals(0, PagosPedidosCliente::totalNeto($pedido->fresh()));
        $this->assertEquals(-40, array_sum(array_column(
            AnticiposControlDiario::para($this->jutiapa->id, today()->toDateString()),
            'monto',
        )));

        $this->putJson("/pedidos/clientes/{$pedido->id}", [
            'cantidad' => 2,
            'estado' => 'cancelado',
            'fecha_entrega' => today()->addDay()->toDateString(),
        ])->assertOk();
        $this->assertSame(2, $pedido->pagos()->count());
    }

    public function test_el_admin_registra_pagos_en_la_sucursal_del_movimiento_y_cancela_con_devolucion(): void
    {
        $pedido = $this->pedidoCliente($this->jutiapa);

        $this->actingAs($this->admin)
            ->postJson("/admin/clientes/{$pedido->id}/pagos", [
                'monto' => 50,
                'idempotency_key' => 'b7ef31a8-e8c1-43c0-ae48-c18624e2d6c3',
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->deleteJson("/admin/clientes/{$pedido->id}")
            ->assertStatus(422);

        $datos = [
            'sabor' => 'Fresas',
            'tamano' => 'Mediano',
            'cantidad' => 2,
            'precio' => 125,
            'sucursal_id' => $this->progreso->id,
            'fecha_entrega' => today()->addDay()->toDateString(),
            'estado' => 'pendiente',
        ];
        $this->actingAs($this->admin)
            ->putJson("/admin/clientes/{$pedido->id}", $datos)
            ->assertOk();

        $this->assertCount(1, AnticiposControlDiario::para($this->jutiapa->id, today()->toDateString()));
        $this->assertCount(0, AnticiposControlDiario::para($this->progreso->id, today()->toDateString()));

        $datos['estado'] = 'cancelado';
        $this->actingAs($this->admin)
            ->putJson("/admin/clientes/{$pedido->id}", $datos)
            ->assertOk();

        $devolucion = $pedido->pagos()->where('tipo', 'devolucion')->firstOrFail();
        $this->assertSame($this->progreso->id, $devolucion->sucursal_id);
        $this->assertSame($this->admin->id, $devolucion->recibido_por);
        $this->assertEquals(-50, array_sum(array_column(
            AnticiposControlDiario::para($this->progreso->id, today()->toDateString()),
            'monto',
        )));
    }

    public function test_admin_puede_administrar_usuarios_y_el_comando_reinicia_claves(): void
    {
        $creacion = $this->actingAs($this->admin)->postJson('/admin/usuarios', [
            'name' => 'Tienda Nueva',
            'email' => 'nueva@mipastel.test',
            'rol' => 'sucursal',
            'sucursal_id' => $this->jutiapa->id,
        ])->assertCreated()
            ->assertJsonPath('usuario.email', 'nueva@mipastel.test')
            ->assertJsonStructure(['usuario' => ['password_temporal']]);

        $claveCreada = $creacion->json('usuario.password_temporal');
        $nuevo = User::where('email', 'nueva@mipastel.test')->firstOrFail();
        $this->assertTrue($nuevo->debe_cambiar_clave);
        $auditoriaCreacion = Auditoria::where('accion', 'crear')->where('recurso_id', $nuevo->id)->firstOrFail();
        $this->assertStringNotContainsString($claveCreada, json_encode($auditoriaCreacion->datos));

        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'sesion-usuario-nuevo',
            'user_id' => $nuevo->id,
            'payload' => '',
            'last_activity' => time(),
        ]);
        $reseteo = $this->actingAs($this->admin)->postJson("/admin/usuarios/{$nuevo->id}/clave")
            ->assertOk()->assertJsonStructure(['password_temporal']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesion-usuario-nuevo']);

        $auditoriaReseteo = Auditoria::where('accion', 'restablecer_clave')->where('recurso_id', $nuevo->id)->firstOrFail();
        $this->assertStringNotContainsString($reseteo->json('password_temporal'), json_encode($auditoriaReseteo->datos));

        $this->artisan('mipastel:clave', ['email' => $nuevo->email, '--password' => 'clave-prueba-123'])
            ->assertSuccessful();
        $this->assertTrue(Hash::check('clave-prueba-123', $nuevo->fresh()->password));
    }

    public function test_panel_de_usuarios_muestra_estado_y_controles(): void
    {
        $this->actingAs($this->admin)->get('/admin/usuarios')
            ->assertOk()
            ->assertSee('Estado')
            ->assertSee('Activa')
            ->assertSee('Desactivar')
            ->assertSee('No puedes desactivar tu propia cuenta')
            ->assertSee('data-resetear="'.$this->admin->id.'"', false)
            ->assertSee('data-resetear="'.$this->tiendaJutiapa->id.'"', false);
    }

    public function test_panel_de_contrasenas_es_distinto_y_permite_administrar_claves_de_admin_y_sucursales(): void
    {
        $this->actingAs($this->admin)->get('/admin/contrasenas')
            ->assertOk()
            ->assertSee($this->admin->email)
            ->assertSee($this->tiendaJutiapa->email)
            ->assertSee('data-cambiar="'.$this->admin->id.'"', false)
            ->assertSee('data-cambiar="'.$this->tiendaJutiapa->id.'"', false)
            ->assertSee('Mostrar contraseñas')
            ->assertDontSee('Crear usuario')
            ->assertDontSee('data-estado=', false);
    }

    public function test_admin_puede_definir_contrasena_de_una_sucursal_y_revocar_sus_sesiones(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'sesion-sucursal',
            'user_id' => $this->tiendaJutiapa->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($this->admin)
            ->putJson("/admin/contrasenas/{$this->tiendaJutiapa->id}", [
                'password' => 'clave-elegida-segura-123',
                'password_confirmation' => 'clave-elegida-segura-123',
            ])
            ->assertOk()
            ->assertJsonPath('sesion_cerrada', false);

        $this->assertTrue(Hash::check('clave-elegida-segura-123', $this->tiendaJutiapa->fresh()->password));
        $this->assertFalse($this->tiendaJutiapa->fresh()->debe_cambiar_clave);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesion-sucursal']);

        $auditoria = Auditoria::where('accion', 'restablecer_clave')
            ->where('recurso_id', $this->tiendaJutiapa->id)
            ->firstOrFail();
        $this->assertStringNotContainsString('clave-elegida-segura-123', json_encode($auditoria->datos));
    }

    public function test_admin_debe_confirmar_su_contrasena_actual_para_cambiar_la_propia(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/admin/contrasenas/{$this->admin->id}", [
                'password' => 'clave-admin-nueva-123',
                'password_confirmation' => 'clave-admin-nueva-123',
                'current_password' => 'incorrecta',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')
            ->assertJsonPath('errors.current_password.0', 'La contraseña actual no es correcta.');

        $this->actingAs($this->admin)
            ->putJson("/admin/contrasenas/{$this->admin->id}", [
                'password' => 'clave-admin-nueva-123',
                'password_confirmation' => 'clave-admin-nueva-123',
                'current_password' => 'clave-de-prueba',
            ])
            ->assertOk()
            ->assertJsonPath('sesion_cerrada', true);

        $this->assertGuest();
        $this->assertTrue(Hash::check('clave-admin-nueva-123', $this->admin->fresh()->password));
    }

    public function test_cambiar_la_propia_contrasena_invalida_las_otras_sesiones(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'sesion-anterior',
            'user_id' => $this->tiendaJutiapa->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($this->tiendaJutiapa)
            ->put('/mi-clave', [
                'current_password' => 'clave-de-prueba',
                'password' => 'clave-nueva-segura-123',
                'password_confirmation' => 'clave-nueva-segura-123',
            ])
            ->assertRedirect('/dashboard');

        $this->assertDatabaseMissing('sessions', ['id' => 'sesion-anterior']);
        $this->assertTrue(Hash::check('clave-nueva-segura-123', $this->tiendaJutiapa->fresh()->password));
    }

    public function test_usuario_inactivo_no_puede_iniciar_sesion_y_admin_no_puede_desactivarse(): void
    {
        $inactivo = $this->usuario('inactivo@mipastel.test', 'sucursal', $this->jutiapa);
        $inactivo->update(['activo' => false]);

        $this->post('/login', ['email' => $inactivo->email, 'password' => 'clave-de-prueba'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->admin)->patchJson("/admin/usuarios/{$this->admin->id}/estado", ['activo' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('activo');

        $this->assertTrue($this->admin->fresh()->activo);
    }

    public function test_el_admin_puede_activar_y_desactivar_usuarios_y_no_desactivar_al_ultimo_admin(): void
    {
        $segundoAdmin = $this->usuario('admin2@mipastel.test', 'admin');

        $this->actingAs($this->admin)
            ->patchJson("/admin/usuarios/{$this->tiendaJutiapa->id}/estado", ['activo' => false])
            ->assertOk()
            ->assertJsonPath('activo', false);
        $this->assertFalse($this->tiendaJutiapa->fresh()->activo);

        $this->actingAs($this->admin)
            ->patchJson("/admin/usuarios/{$this->tiendaJutiapa->id}/estado", ['activo' => false])
            ->assertOk()
            ->assertJsonPath('message', 'La cuenta ya está desactivada.');

        $this->actingAs($this->admin)
            ->patchJson("/admin/usuarios/{$this->tiendaJutiapa->id}/estado", ['activo' => true])
            ->assertOk()
            ->assertJsonPath('activo', true);

        $this->actingAs($this->admin)
            ->patchJson("/admin/usuarios/{$this->admin->id}/estado", ['activo' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('activo');

        $this->assertTrue($segundoAdmin->fresh()->activo);
    }

    public function test_restaurar_su_propia_clave_cierra_la_sesion_del_administrador(): void
    {
        $this->actingAs($this->admin)
            ->postJson("/admin/usuarios/{$this->admin->id}/clave")
            ->assertOk()
            ->assertJsonStructure(['password_temporal']);

        $this->assertGuest();
        $this->assertTrue($this->admin->fresh()->debe_cambiar_clave);
    }

    public function test_cuenta_temporal_solo_puede_cambiar_clave_hasta_actualizarla(): void
    {
        $temporal = $this->usuario('temporal@mipastel.test', 'sucursal', $this->jutiapa);
        $temporal->update(['debe_cambiar_clave' => true]);

        $this->actingAs($temporal)->get('/pedidos')->assertRedirect('/mi-clave');
        $this->actingAs($temporal)->put('/mi-clave', [
            'current_password' => 'clave-de-prueba',
            'password' => 'una-clave-nueva-segura',
            'password_confirmation' => 'una-clave-nueva-segura',
        ])->assertRedirect('/dashboard');

        $this->assertFalse($temporal->fresh()->debe_cambiar_clave);
        $this->actingAs($temporal->fresh())->get('/pedidos')->assertOk();
    }

    public function test_una_tienda_no_entra_a_las_pantallas_del_administrador(): void
    {
        foreach (['/admin', '/admin/precios', '/admin/auditoria', '/admin/reportes', '/admin/usuarios', '/admin/contrasenas', '/productos'] as $ruta) {
            $this->actingAs($this->tiendaJutiapa)->get($ruta)->assertForbidden();
        }

        $this->actingAs($this->tiendaJutiapa)
            ->putJson('/admin/precios', [])->assertForbidden();
    }

    public function test_el_admin_si_entra_al_panel(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk();
    }

    public function test_acceso_a_usuarios_aparece_en_inicio_solo_para_el_admin(): void
    {
        $respuestaAdmin = $this->actingAs($this->admin)->get('/dashboard');
        $respuestaAdmin
            ->assertOk()
            ->assertSee('Usuarios')
            ->assertSee('Contraseñas')
            ->assertSee('class="btn btn-sm btn-outline-success"', false)
            ->assertSee('/admin/contrasenas')
            ->assertDontSee('Mi contraseña')
            ->assertSee('Control diario')
            ->assertSee('href="/admin/usuarios"', false);

        $this->assertMatchesRegularExpression(
            '~<div class="d-flex align-items-center gap-2 ms-auto">\s*<a class="btn btn-sm btn-outline-success" href="[^"]*/admin/contrasenas">Contraseñas</a>\s*<form method="POST" action="/logout"~',
            $respuestaAdmin->getContent(),
        );

        $this->actingAs($this->tiendaJutiapa)->get('/dashboard')
            ->assertOk()
            ->assertDontSee('href="/admin/usuarios"', false)
            ->assertDontSee('Contraseñas')
            ->assertDontSee('Mi contraseña');
    }

    public function test_la_pantalla_de_pedidos_muestra_datos_del_cliente_y_pagos(): void
    {
        $this->actingAs($this->tiendaJutiapa)->get('/pedidos')
            ->assertOk()
            ->assertSee('Nombre del cliente')
            ->assertSee('Teléfono')
            ->assertSee('Anticipo inicial recibido hoy (Q)');
    }

    public function test_admin_filtra_por_fecha_de_registro_aunque_la_entrega_sea_futura(): void
    {
        $normal = $this->pedido($this->jutiapa, today()->addDay()->toDateString());
        $cliente = $this->pedidoCliente($this->jutiapa, today()->addDay()->toDateString());
        $ayer = $this->pedido($this->jutiapa);
        $ayer->update(['fecha' => now()->subDay()]);

        $this->actingAs($this->admin)
            ->getJson('/admin/normales?'.http_build_query([
                'fecha_inicio' => today()->toDateString(),
                'fecha_fin' => today()->toDateString(),
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'pedidos')
            ->assertJsonPath('pedidos.0.id', $normal->id);

        $this->actingAs($this->admin)
            ->getJson('/admin/clientes?'.http_build_query([
                'fecha_inicio' => today()->toDateString(),
                'fecha_fin' => today()->toDateString(),
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'pedidos')
            ->assertJsonPath('pedidos.0.id', $cliente->id);
    }

    public function test_pedidos_registrados_se_muestran_el_mismo_dia_en_ambos_listados(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-01-15 20:30:00', 'America/Guatemala'));

        try {
            $this->actingAs($this->tiendaJutiapa)
                ->postJson('/pedidos/normales', [
                    'sabor' => 'Fresas',
                    'tamano' => 'Mediano',
                    'cantidad' => 1,
                    'fecha_entrega' => today()->addDay()->toDateString(),
                    'idempotency_key' => '54990c48-55ea-4cb0-861d-d89f3fb16e7a',
                ])
                ->assertCreated();

            $this->postJson('/pedidos/clientes', [
                'nombre_cliente' => 'Ana López',
                'telefono_cliente' => '5555-0101',
                'sabor' => 'Fresas',
                'tamano' => 'Mediano',
                'cantidad' => 1,
                'fecha_entrega' => today()->addDay()->toDateString(),
                'idempotency_key' => '5de854c2-b5bf-46eb-ae51-adbb2b70c3f6',
            ])->assertCreated();

            $this->getJson('/pedidos/normales')->assertOk()->assertJsonCount(1, 'pedidos');
            $this->getJson('/pedidos/clientes')->assertOk()->assertJsonCount(1, 'pedidos');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_botones_de_editar_y_eliminar_pedido_admin_funcionan_en_ambos_listados(): void
    {
        $normal = $this->pedido($this->jutiapa);
        $cliente = $this->pedidoCliente($this->jutiapa);
        $datos = [
            'sabor' => 'Vainilla',
            'tamano' => 'Grande',
            'cantidad' => 3,
            'precio' => 150,
            'sucursal_id' => $this->progreso->id,
            'fecha_entrega' => today()->addDays(2)->toDateString(),
            'detalles' => 'Sin nueces',
        ];

        $this->actingAs($this->admin)
            ->putJson("/admin/normales/{$normal->id}", $datos)
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('pedidos_normales', [
            'id' => $normal->id,
            'sucursal_id' => $this->progreso->id,
            'sabor' => 'Vainilla',
            'cantidad' => 3,
        ]);

        $this->actingAs($this->admin)
            ->putJson("/admin/clientes/{$cliente->id}", $datos + [
                'color' => 'Azul',
                'dedicatoria' => 'Felicidades',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseHas('pedidos_clientes', [
            'id' => $cliente->id,
            'sucursal_id' => $this->progreso->id,
            'color' => 'Azul',
            'dedicatoria' => 'Felicidades',
        ]);

        $this->actingAs($this->admin)->deleteJson("/admin/normales/{$normal->id}")->assertOk();
        $this->actingAs($this->admin)->deleteJson("/admin/clientes/{$cliente->id}")->assertOk();
        $this->assertDatabaseMissing('pedidos_normales', ['id' => $normal->id]);
        $this->assertDatabaseMissing('pedidos_clientes', ['id' => $cliente->id]);
    }

    public function test_sucursal_puede_entregar_y_abonar_un_pedido_vencido_sin_editar_sus_datos(): void
    {
        $pedido = $this->pedidoCliente($this->jutiapa, today()->subDay()->toDateString());

        $this->actingAs($this->tiendaJutiapa)
            ->putJson("/pedidos/clientes/{$pedido->id}", [
                'estado' => 'entregado',
                'cantidad' => 99,
                'precio' => 1,
                'sabor' => 'Otro',
            ])
            ->assertOk();

        $pedido->refresh();
        $this->assertSame('entregado', $pedido->estado);
        $this->assertSame(2, $pedido->cantidad);
        $this->assertEquals(125, $pedido->precio);
        $this->assertSame('Fresas', $pedido->sabor);

        $this->actingAs($this->tiendaJutiapa)
            ->postJson("/pedidos/clientes/{$pedido->id}/pagos", [
                'monto' => 50,
                'idempotency_key' => '1d8f9a23-fb5a-42ef-a0fc-46d7b42fd103',
            ])
            ->assertOk();

        $this->assertEquals(50, $pedido->fresh()->anticipo);
        $this->assertEquals(200, $pedido->fresh()->saldo);
    }

    public function test_sucursal_no_puede_marcar_como_entregado_un_pedido_vencido_cancelado(): void
    {
        $pedido = $this->pedidoCliente($this->jutiapa, today()->subDay()->toDateString());
        $pedido->update(['estado' => 'cancelado', 'saldo' => 0]);

        $this->actingAs($this->tiendaJutiapa)
            ->putJson("/pedidos/clientes/{$pedido->id}", [
                'estado' => 'entregado',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Un pedido cancelado no se puede marcar como entregado.');

        $this->assertSame('cancelado', $pedido->fresh()->estado);
        $this->assertEquals(0, $pedido->fresh()->saldo);
    }

    public function test_admin_cierra_en_bloque_solo_pedidos_de_cliente_pendientes_vencidos_sin_devolver_anticipos(): void
    {
        $vencidoConAnticipo = $this->pedidoCliente($this->jutiapa, today()->subDays(8)->toDateString());
        $vencidoSinAnticipo = $this->pedidoCliente($this->progreso, today()->subDays(8)->toDateString());
        PagosPedidosCliente::registrar($vencidoConAnticipo, 250, $this->tiendaJutiapa, 'anticipo');

        $entregaHoy = $this->pedidoCliente($this->jutiapa, today()->toDateString());
        $entregaFutura = $this->pedidoCliente($this->progreso, today()->addDay()->toDateString());
        $entregadoVencido = $this->pedidoCliente($this->jutiapa, today()->subDays(8)->toDateString());
        $entregadoVencido->update(['estado' => 'entregado']);

        $conSaldo = $this->pedidoCliente($this->jutiapa, today()->subDays(8)->toDateString());
        PagosPedidosCliente::registrar($conSaldo, 25, $this->tiendaJutiapa, 'anticipo');

        $this->actingAs($this->tiendaJutiapa)
            ->getJson('/admin/clientes/cerrar-vencidos')
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->getJson('/admin/clientes/cerrar-vencidos?dias=7')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('entregados', 1)
            ->assertJsonPath('pendientes_revision', 2);

        $this->actingAs($this->admin)
            ->postJson('/admin/clientes/cerrar-vencidos')
            ->assertOk()
            ->assertJsonPath('cerrados', 1)
            ->assertJsonPath('pendientes_revision', 2);

        $this->assertSame('entregado', $vencidoConAnticipo->fresh()->estado);
        $this->assertSame('pendiente', $vencidoSinAnticipo->fresh()->estado);
        $this->assertSame('pendiente', $conSaldo->fresh()->estado);
        $this->assertEquals(250, $vencidoConAnticipo->fresh()->anticipo);
        $this->assertEquals(0, $vencidoConAnticipo->fresh()->saldo);
        $this->assertEquals(250, PagosPedidosCliente::totalNeto($vencidoConAnticipo->fresh()));
        $this->assertDatabaseMissing('pagos_pedidos_clientes', [
            'pedido_cliente_id' => $vencidoConAnticipo->id,
            'tipo' => 'devolucion',
        ]);
        $this->assertDatabaseMissing('pagos_pedidos_clientes', [
            'pedido_cliente_id' => $vencidoSinAnticipo->id,
            'tipo' => 'devolucion',
        ]);
        $this->assertSame('pendiente', $entregaHoy->fresh()->estado);
        $this->assertSame('pendiente', $entregaFutura->fresh()->estado);
        $this->assertSame('entregado', $entregadoVencido->fresh()->estado);
    }

    public function test_listados_informan_si_un_pedido_pendiente_esta_vencido(): void
    {
        $vencido = $this->pedidoCliente($this->jutiapa, today()->subDay()->toDateString());
        $entregaHoy = $this->pedidoCliente($this->jutiapa, today()->toDateString());
        $entregado = $this->pedidoCliente($this->jutiapa, today()->subDay()->toDateString());
        $entregado->update(['estado' => 'entregado']);

        $tiendaPedidos = $this->actingAs($this->tiendaJutiapa)
            ->getJson('/pedidos/clientes?fecha='.today()->toDateString())
            ->assertOk()
            ->json('pedidos');
        $tiendaPorId = collect($tiendaPedidos)->keyBy('id');
        $this->assertTrue($tiendaPorId[$vencido->id]['vencido']);
        $this->assertFalse($tiendaPorId[$entregaHoy->id]['vencido']);
        $this->assertFalse($tiendaPorId[$entregado->id]['vencido']);

        $adminPedidos = $this->actingAs($this->admin)
            ->getJson('/admin/clientes?'.http_build_query([
                'fecha_inicio' => today()->toDateString(),
                'fecha_fin' => today()->toDateString(),
            ]))
            ->assertOk()
            ->json('pedidos');
        $adminPorId = collect($adminPedidos)->keyBy('id');
        $this->assertTrue($adminPorId[$vencido->id]['vencido']);
        $this->assertFalse($adminPorId[$entregaHoy->id]['vencido']);
        $this->assertFalse($adminPorId[$entregado->id]['vencido']);

        $this->actingAs($this->admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Vista previa y cierre');
    }
}
