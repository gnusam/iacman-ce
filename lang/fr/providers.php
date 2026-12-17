<?php

return [
    'navigation' => 'Fournisseurs',
    'model' => 'fournisseur',
    'plural' => 'fournisseurs',
    'never_collected' => 'Jamais collecté',
    'fields' => [
        'key' => 'Clé',
        'kind' => 'Intégration',
        'label' => 'Libellé',
        'account' => 'Compte',
        'enabled' => 'Collecté',
        'billable' => 'Facturé',
        'resources' => 'Ressources',
        'last_collected_at' => 'Dernière collecte',
    ],
    'help' => [
        'account' => 'Une note pour distinguer les comptes d\'une même intégration. Jamais un identifiant : ceux-là restent dans l\'environnement.',
        'enabled' => 'Désactivé, le fournisseur est ignoré par la collecte et par la détection des ressources disparues.',
        'billable' => 'Désactivé, une ressource sans coût se lit « non facturé par ce fournisseur », pas comme un coût inconnu.',
    ],
];
