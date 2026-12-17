<?php

return [
    'navigation' => 'Clientes',
    'model' => 'cliente',
    'plural' => 'clientes',
    'synced_notice' => 'Sincronizado desde :source: estos campos pertenecen a su origen y son de solo lectura aquí. Los recursos asociados más abajo siguen siendo editables.',
    'source' => [
        'manual' => 'Manual',
    ],
    'fields' => [
        'name' => 'Nombre',
        'email' => 'Correo electrónico',
        'phone' => 'Teléfono',
        'address' => 'Dirección',
        'zip' => 'C. P.',
        'city' => 'Ciudad',
        'registration_number' => 'Número de registro',
        'active' => 'Activo',
        'source' => 'Origen',
        'resources' => 'Recursos',
        'last_synced_at' => 'Última sincronización',
    ],
    'filters' => [
        'inactive' => 'Inactivos',
    ],
    'relations' => [
        'resources' => 'Recursos',
    ],
];
