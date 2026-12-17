<?php

return [
    'navigation' => 'Clients',
    'model' => 'client',
    'plural' => 'clients',
    'synced_notice' => 'Synchronisé depuis :source : ces champs appartiennent à leur source et sont en lecture seule ici. Les ressources rattachées ci-dessous restent modifiables.',
    'source' => [
        'manual' => 'Saisi à la main',
    ],
    'fields' => [
        'name' => 'Nom',
        'email' => 'E-mail',
        'phone' => 'Téléphone',
        'address' => 'Adresse',
        'zip' => 'CP',
        'city' => 'Ville',
        'registration_number' => 'Numéro d\'immatriculation',
        'active' => 'Actif',
        'source' => 'Source',
        'resources' => 'Ressources',
        'last_synced_at' => 'Dernière synchronisation',
    ],
    'filters' => [
        'inactive' => 'Inactifs',
    ],
    'relations' => [
        'resources' => 'Ressources',
    ],
    'sync' => [
        'none' => 'Aucune source de clients déclarée.',
        'unknown_source' => 'Aucune source de clients déclarée n\'a la clé :key.',
        'empty_id' => 'Un client sans identifiant a été renvoyé.',
        'done' => ':key : :synced client(s) synchronisé(s), :deactivated désactivé(s).',
        'failed' => ':key : la synchronisation a échoué, rien n\'a été enregistré : :message',
    ],
];
