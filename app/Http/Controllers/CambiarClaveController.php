<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Support\InvalidarSesionesUsuario;
use Illuminate\Http\Request;

class CambiarClaveController extends Controller
{
    public function edit()
    {
        return view('auth.cambiar-clave');
    }

    public function update(Request $request)
    {
        $datos = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:12', 'confirmed', 'different:current_password'],
        ]);

        $usuario = $request->user();
        $usuario->password = $datos['password'];
        $usuario->debe_cambiar_clave = false;
        $usuario->save();
        InvalidarSesionesUsuario::invalidar($usuario);

        Auditoria::registrar(
            'cambiar_clave',
            'usuario',
            $usuario->id,
            ['email' => $usuario->email],
            $usuario->sucursal_id,
        );

        return redirect()->route('dashboard')->with('ok', 'Tu contraseña se actualizó correctamente.');
    }
}
