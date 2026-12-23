<?php

declare(strict_types=1);

return [
    'consents' => [
        'label' => 'Elecciones sobre las cookies',
        'category' => 'Lo que elegiste sobre las cookies con la sesión iniciada: categorías, fecha, navegador y una huella de la dirección IP',
        'purpose' => 'Poder demostrar qué consentiste o rechazaste, y cuándo',
        'record' => 'Elección del :date',
        'removed_category' => 'Una categoría que ya no existe',
        'fields' => [
            'accepted' => 'Categorías aceptadas',
            'rejected' => 'Categorías rechazadas',
            'method' => 'Cómo se dio',
            'browser' => 'Navegador',
            'expires_at' => 'Caduca',
        ],
    ],
];
