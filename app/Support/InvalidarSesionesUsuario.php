<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class InvalidarSesionesUsuario
{
    public static function invalidar(User $usuario): void
    {
        if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $usuario->id)->delete();
        }

        $usuario->setRememberToken(Str::random(60));
        $usuario->save();
    }
}
