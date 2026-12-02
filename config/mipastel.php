<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cuenta de administrador inicial
    |--------------------------------------------------------------------------
    |
    | La usa DatabaseSeeder solo cuando NO existe ese correo. Si ADMIN_PASSWORD
    | está vacío, el seeder genera una contraseña aleatoria y la muestra una vez.
    |
    */

    'admin_email' => env('ADMIN_EMAIL', 'admin@mipastel.test'),

    'admin_password' => env('ADMIN_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Días hacia atrás que una sucursal puede corregir su control diario
    |--------------------------------------------------------------------------
    |
    | El administrador no tiene límite. Nadie puede guardar fechas futuras.
    |
    */

    'control_dias_atras' => (int) env('CONTROL_DIAS_ATRAS', 7),

];
