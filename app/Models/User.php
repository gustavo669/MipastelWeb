<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'rol', 'sucursal_id', 'activo', 'debe_cambiar_clave'])]
#[Hidden(['password', 'remember_token', 'activo', 'debe_cambiar_clave'])]
class User extends Authenticatable
{
    protected $attributes = [
        'activo' => true,
        'debe_cambiar_clave' => false,
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'debe_cambiar_clave' => 'boolean',
        ];
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class);
    }
}
