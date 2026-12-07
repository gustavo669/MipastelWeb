<?php

use App\Http\Controllers\AdminAuditoriaController;
use App\Http\Controllers\AdminControlDiarioController;
use App\Http\Controllers\AdminPedidosController;
use App\Http\Controllers\AdminPrecioController;
use App\Http\Controllers\AdminUsuariosController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CambiarClaveController;
use App\Http\Controllers\ControlDiarioController;
use App\Http\Controllers\ControlDiarioPdfController;
use App\Http\Controllers\PedidoClienteController;
use App\Http\Controllers\PedidoTiendaController;
use App\Http\Controllers\PrecioController;
use App\Http\Controllers\ReportePdfController;
use App\Models\Producto;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

// Aviso que el service worker muestra cuando no hay internet (debe ser público)
Route::view('/offline', 'offline');

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);

// Para cualquier usuario con sesión iniciada
Route::middleware(['auth', 'cuenta.activa'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/mi-clave', [CambiarClaveController::class, 'edit'])->name('clave.edit');
    Route::put('/mi-clave', [CambiarClaveController::class, 'update'])->name('clave.update');
    Route::view('/dashboard', 'dashboard')->name('dashboard');

    // Precio de un sabor y tamaño
    Route::get('/api/obtener-precio', [PrecioController::class, 'obtener']);

    // Pedidos de tienda y de cliente (cada sucursal ve y toca solo lo suyo)
    Route::get('/pedidos', [PedidoTiendaController::class, 'index'])->name('pedidos');
    Route::get('/pedidos/normales', [PedidoTiendaController::class, 'listar']);
    Route::post('/pedidos/normales', [PedidoTiendaController::class, 'store']);
    Route::put('/pedidos/normales/{pedido}', [PedidoTiendaController::class, 'update']);
    Route::delete('/pedidos/normales/{pedido}', [PedidoTiendaController::class, 'destroy']);

    Route::get('/pedidos/clientes', [PedidoClienteController::class, 'listar']);
    Route::post('/pedidos/clientes', [PedidoClienteController::class, 'store']);
    Route::put('/pedidos/clientes/{pedido}', [PedidoClienteController::class, 'update']);
    Route::post('/pedidos/clientes/{pedido}/pagos', [PedidoClienteController::class, 'registrarPago']);
    Route::delete('/pedidos/clientes/{pedido}', [PedidoClienteController::class, 'destroy']);

    // Control diario: el admin elige sucursal, cada tienda solo ve la suya
    Route::get('/control-diario', [ControlDiarioController::class, 'edit'])->name('control.edit');
    Route::post('/control-diario', [ControlDiarioController::class, 'update'])->name('control.update');
    Route::get('/control-diario/pdf', [ControlDiarioPdfController::class, 'una'])->name('control.pdf');
    Route::get('/control-diario/pdf-todas', [ControlDiarioPdfController::class, 'todas'])->name('control.pdf.todas');

    // Solo administrador
    Route::middleware('rol:admin')->group(function () {
        Route::get('/productos', fn () => view('productos.index', [
            'productos' => Producto::where('activo', true)->orderBy('numero_orden')->get(),
        ]))->name('productos');

        Route::prefix('admin')->group(function () {
            Route::get('/usuarios', [AdminUsuariosController::class, 'index'])->name('admin.usuarios');
            Route::get('/contrasenas', [AdminUsuariosController::class, 'contrasenas'])->name('admin.contrasenas');
            Route::put('/contrasenas/{usuario}', [AdminUsuariosController::class, 'actualizarContrasena']);
            Route::post('/usuarios', [AdminUsuariosController::class, 'store']);
            Route::post('/usuarios/{usuario}/clave', [AdminUsuariosController::class, 'resetear']);
            Route::patch('/usuarios/{usuario}/estado', [AdminUsuariosController::class, 'cambiarEstado']);

            // Pedidos de todas las sucursales
            Route::get('/', [AdminPedidosController::class, 'index'])->name('admin');
            Route::get('/normales', [AdminPedidosController::class, 'normales']);
            Route::put('/normales/{pedido}', [AdminPedidosController::class, 'updateNormal']);
            Route::delete('/normales/{pedido}', [AdminPedidosController::class, 'destroyNormal']);
            Route::get('/clientes', [AdminPedidosController::class, 'clientes']);
            Route::get('/clientes/cerrar-vencidos', [AdminPedidosController::class, 'vistaPreviaVencidos']);
            Route::post('/clientes/cerrar-vencidos', [AdminPedidosController::class, 'cerrarVencidos']);
            Route::put('/clientes/{pedido}', [AdminPedidosController::class, 'updateCliente']);
            Route::post('/clientes/{pedido}/pagos', [AdminPedidosController::class, 'registrarPago']);
            Route::delete('/clientes/{pedido}', [AdminPedidosController::class, 'destroyCliente']);

            // Reportes PDF (producción y ventas)
            Route::get('/reportes', [ReportePdfController::class, 'index'])->name('admin.reportes');
            Route::get('/reportes/produccion', [ReportePdfController::class, 'produccion'])->name('admin.reportes.produccion');
            Route::get('/reportes/ventas', [ReportePdfController::class, 'ventas'])->name('admin.reportes.ventas');

            // Quién capturó el control diario de cada sucursal
            Route::get('/control', [AdminControlDiarioController::class, 'index'])->name('admin.control');
            Route::get('/control/resumen', [AdminControlDiarioController::class, 'resumen']);

            // Historial de auditoría
            Route::get('/auditoria', [AdminAuditoriaController::class, 'index'])->name('admin.auditoria');
            Route::get('/auditoria/lista', [AdminAuditoriaController::class, 'lista']);

            // Precios de pasteles
            Route::get('/precios', [AdminPrecioController::class, 'index'])->name('admin.precios');
            Route::get('/precios/lista', [AdminPrecioController::class, 'listar']);
            Route::put('/precios', [AdminPrecioController::class, 'actualizar']);
            Route::post('/precios', [AdminPrecioController::class, 'store']);
            Route::delete('/precios/{precio}', [AdminPrecioController::class, 'destroy']);
            Route::delete('/productos/{producto}', [AdminPrecioController::class, 'destruirProducto']);
        });
    });
});
