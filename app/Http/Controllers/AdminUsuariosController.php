<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\InvalidarSesionesUsuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminUsuariosController extends Controller
{
    public function index()
    {
        return view('admin.usuarios', [
            'usuarios' => User::with('sucursal')->orderBy('name')->get(),
            'sucursales' => Sucursal::where('activa', true)->orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    public function contrasenas()
    {
        return view('admin.contrasenas', [
            'usuarios' => User::with('sucursal')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'rol' => ['required', Rule::in(['admin', 'sucursal'])],
            'sucursal_id' => ['required_if:rol,sucursal', 'nullable', 'integer', 'exists:sucursales,id'],
        ]);

        if ($datos['rol'] === 'admin') {
            $datos['sucursal_id'] = null;
        }

        $password = Str::password(16, symbols: false);
        $usuario = User::create($datos + [
            'password' => $password,
            'activo' => true,
            'debe_cambiar_clave' => true,
        ]);

        Auditoria::registrar('crear', 'usuario', $usuario->id, [
            'email' => $usuario->email,
            'rol' => $usuario->rol,
            'sucursal_id' => $usuario->sucursal_id,
        ], $usuario->sucursal_id);

        return response()->json([
            'success' => true,
            'message' => 'Usuario creado.',
            'usuario' => [
                'id' => $usuario->id,
                'name' => $usuario->name,
                'email' => $usuario->email,
                'rol' => $usuario->rol,
                'sucursal' => $usuario->sucursal?->nombre,
                'password_temporal' => $password,
            ],
        ], 201);
    }

    public function resetear(Request $request, User $usuario)
    {
        $password = Str::password(16, symbols: false);
        $usuario->password = $password;
        $usuario->debe_cambiar_clave = true;
        $usuario->save();
        InvalidarSesionesUsuario::invalidar($usuario);

        Auditoria::registrar('restablecer_clave', 'usuario', $usuario->id, [
            'email' => $usuario->email,
            'clave_temporal' => true,
        ], $usuario->sucursal_id);

        $sesionCerrada = $request->user()->is($usuario);
        if ($sesionCerrada) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'message' => "Contraseña restablecida para {$usuario->email}.",
            'password_temporal' => $password,
            'sesion_cerrada' => $sesionCerrada,
        ]);
    }

    public function actualizarContrasena(Request $request, User $usuario)
    {
        $esPropiaCuenta = $request->user()->is($usuario);
        $reglas = [
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ];

        if ($esPropiaCuenta) {
            $reglas['current_password'] = ['required', 'current_password'];
            $reglas['password'][] = 'different:current_password';
        }

        $datos = $request->validate($reglas);
        $usuario->password = $datos['password'];
        $usuario->debe_cambiar_clave = false;
        $usuario->save();
        InvalidarSesionesUsuario::invalidar($usuario);

        Auditoria::registrar('restablecer_clave', 'usuario', $usuario->id, [
            'email' => $usuario->email,
            'clave_temporal' => false,
            'asignada_por_admin' => true,
        ], $usuario->sucursal_id);

        if ($esPropiaCuenta) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'message' => "Contraseña actualizada para {$usuario->email}.",
            'sesion_cerrada' => $esPropiaCuenta,
        ]);
    }

    public function cambiarEstado(Request $request, User $usuario)
    {
        $datos = $request->validate(['activo' => ['required', 'boolean']]);
        $activo = (bool) $datos['activo'];
        $usuarioId = $usuario->id;

        return DB::transaction(function () use ($request, $usuarioId, $activo) {
            $usuario = User::findOrFail($usuarioId);

            if (! $activo && $usuario->id === $request->user()->id) {
                throw ValidationException::withMessages(['activo' => 'No puedes desactivar tu propia cuenta.']);
            }

            if (! $activo && $usuario->rol === 'admin') {
                $administradoresActivos = User::where('rol', 'admin')
                    ->where('activo', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);

                if ($administradoresActivos->contains('id', $usuarioId) && $administradoresActivos->count() <= 1) {
                    throw ValidationException::withMessages(['activo' => 'Debe quedar al menos un administrador activo.']);
                }
            }

            $usuario = User::whereKey($usuarioId)->lockForUpdate()->firstOrFail();

            if ($usuario->activo === $activo) {
                return response()->json([
                    'success' => true,
                    'activo' => $activo,
                    'message' => $activo ? 'La cuenta ya está activa.' : 'La cuenta ya está desactivada.',
                ]);
            }

            $usuario->activo = $activo;
            $usuario->save();
            if (! $activo) {
                InvalidarSesionesUsuario::invalidar($usuario);
            }

            Auditoria::registrar($activo ? 'activar' : 'desactivar', 'usuario', $usuario->id, [
                'email' => $usuario->email,
                'activo' => $activo,
            ], $usuario->sucursal_id);

            return response()->json([
                'success' => true,
                'activo' => $activo,
                'message' => $activo ? 'Cuenta activada.' : 'Cuenta desactivada.',
            ]);
        });
    }
}
