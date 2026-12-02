<?php

namespace App\Http\Controllers;

use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminUsuariosController extends Controller
{
    public function index()
    {
        return view('admin.usuarios', [
            'usuarios' => User::with('sucursal')->orderBy('name')->get(),
            'sucursales' => Sucursal::where('activa', true)->orderBy('nombre')->get(['id', 'nombre']),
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
        $usuario = User::create($datos + ['password' => $password]);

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

    public function resetear(User $usuario)
    {
        $password = Str::password(16, symbols: false);
        $usuario->password = $password;
        $usuario->save();

        return response()->json([
            'success' => true,
            'message' => "Contraseña restablecida para {$usuario->email}.",
            'password_temporal' => $password,
        ]);
    }
}
