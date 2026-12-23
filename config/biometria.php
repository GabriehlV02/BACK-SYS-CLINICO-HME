<?php

return [
    'clave' => env('HME_BIOMETRIA_CLAVE'),
    'estacion' => env('HME_BIOMETRIA_ESTACION', 'hme-local'),
    'origenes' => ['http://localhost:5100', 'http://localhost:5150', 'http://127.0.0.1:5100', 'http://127.0.0.1:5150', 'https://localhost:5100', 'https://localhost:5150', 'https://127.0.0.1:5100', 'https://127.0.0.1:5150', 'https://192.168.2.42:5100', 'https://192.168.2.42:5150', 'https://192.168.2.118:5000', 'https://192.168.2.118:5050'],
];
