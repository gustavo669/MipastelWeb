<?php

namespace Tests\Feature;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_aplica_cabeceras_de_proteccion_y_solo_envia_hsts_en_https(): void
    {
        $this->get('/login')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->withHeaders(['X-Forwarded-Proto' => 'https'])->get('/login')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
