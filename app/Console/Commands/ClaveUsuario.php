<?php

namespace App\Console\Commands;

use App\Models\Auditoria;
use App\Models\User;
use App\Support\InvalidarSesionesUsuario;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ClaveUsuario extends Command
{
    protected $signature = 'mipastel:clave {email? : Correo de la cuenta} {--password= : Contraseña nueva; si se omite se genera una aleatoria}';

    protected $description = 'Restablece la contraseña de una cuenta Mi Pastel';

    public function handle(): int
    {
        $email = $this->argument('email') ?: $this->ask('Correo de la cuenta');
        $usuario = User::where('email', $email)->first();

        if (! $usuario) {
            $this->error("No existe una cuenta con el correo {$email}.");

            return self::FAILURE;
        }

        $password = $this->option('password') ?: Str::password(16, symbols: false);
        if (strlen($password) < 12) {
            $this->error('La contraseña debe tener al menos 12 caracteres.');

            return self::FAILURE;
        }

        $usuario->password = $password;
        $usuario->debe_cambiar_clave = true;
        $usuario->save();
        InvalidarSesionesUsuario::invalidar($usuario);

        Auditoria::registrar(
            'restablecer_clave',
            'usuario',
            $usuario->id,
            ['email' => $usuario->email, 'clave_temporal' => true],
            $usuario->sucursal_id,
            null,
            'consola',
        );

        $this->info("Contraseña restablecida para {$usuario->email}.");
        $this->line("Contraseña temporal: {$password}");
        $this->warn('Entrégala de forma segura; no se puede volver a consultar.');

        return self::SUCCESS;
    }
}
