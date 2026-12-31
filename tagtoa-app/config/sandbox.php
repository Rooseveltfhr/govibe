<?php

// Lu par App\Http\Middleware\SandboxGate. Ici (et non via env() dans le code) : après `config:cache`, env() ne lit plus le .env.
return [
    'user'          => env('SANDBOX_USER', ''),
    'password_hash' => env('SANDBOX_PASSWORD_HASH', ''),
];
