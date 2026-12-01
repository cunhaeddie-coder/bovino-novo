<?php

// DA11 (A12): só a origem do site (FRONTEND_URL), com credenciais (cookie de
// sessão). Nada de "*": com credenciais o navegador recusaria de qualquer jeito.
return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
