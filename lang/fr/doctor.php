<?php

return [
    'none' => "Aucune intégration n'est installée.",
    'summary' => 'Intégrations installées : :installed. Instances configurées : :instances.',
    'status' => [
        'configured' => 'configurée',
        'incomplete' => 'incomplète',
        'absent' => 'non configurée',
    ],
    'missing' => 'manquant : :variables',
    'errors' => 'Erreurs de configuration :',
    'healthy' => 'Rien à corriger : toute instance commencée est complète.',
    'failed' => 'Une correction est nécessaire : voir les instances incomplètes et les erreurs ci-dessus.',
    'example' => [
        'secret' => 'secret',
        'optional' => 'facultatif',
        'default' => 'défaut : :value',
        'instances' => 'Plusieurs comptes : définir :prefix_INSTANCES=default,second, puis :prefix_SECOND_<CHAMP> pour le second.',
    ],
];
