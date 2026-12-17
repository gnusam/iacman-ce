<?php

return [
    'navigation' => 'Clients',
    'model' => 'client',
    'plural' => 'clients',
    'synced_notice' => 'Synchronised from :source: these fields belong to their source and are read-only here. The resources attached below stay editable.',
    'source' => [
        'manual' => 'Manual',
    ],
    'fields' => [
        'name' => 'Name',
        'email' => 'Email',
        'phone' => 'Phone',
        'address' => 'Address',
        'zip' => 'ZIP code',
        'city' => 'City',
        'registration_number' => 'Registration number',
        'active' => 'Active',
        'source' => 'Source',
        'resources' => 'Resources',
        'last_synced_at' => 'Last synchronised',
    ],
    'filters' => [
        'inactive' => 'Inactive',
    ],
    'relations' => [
        'resources' => 'Resources',
    ],
];
