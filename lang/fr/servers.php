<?php

return [
    'navigation' => 'Serveurs',
    'model' => 'serveur',
    'plural' => 'serveurs',
    'fields' => [
        'name' => 'Nom',
        'hostname' => 'Nom d\'hôte',
        'reverse_dns' => 'DNS inverse',
        'os' => 'Système d\'exploitation',
        'service_type' => 'Service',
        'decommission_at' => 'Décommission prévue',
        'lifecycle' => 'Cycle de vie',
        'ports_services' => 'Ports et services',
        'notes' => 'Notes',
        'resources' => 'Ressources',
        'cost' => 'Coût mensuel',
    ],
    'lifecycle' => [
        'active' => 'Actif',
        'to_decommission' => 'À décommissionner',
        'archived' => 'Archivé',
        'terminated' => 'Terminé',
    ],
    'cost' => [
        'none' => 'Aucune ressource chiffrée',
    ],
    'relations' => [
        'resources' => 'Ressources',
        'hosted' => 'Applications hébergées',
    ],
];
