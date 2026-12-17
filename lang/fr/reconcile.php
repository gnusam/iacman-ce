<?php

return [
    'force_needs_provider' => '--force demande la clé d\'un fournisseur : il ne doit pas couvrir une panne chez un autre.',
    'stale' => ':key : aucune collecte réussie depuis :hours heures, ignoré.',
    'gone' => ':key : :name (:type) n\'est plus renvoyée depuis le :date.',
    'breaker' => ':key : la dernière collecte n\'a pas renvoyé :gone des :active ressources actives, aucune n\'a été marquée. Si elles ont vraiment disparu : php artisan iacman:reconcile-gone :key --force',
    'type_breaker' => ':key : la dernière collecte n\'a renvoyé aucune ressource de type :type, les :gone actives n\'ont pas été marquées. Si elles ont vraiment disparu : php artisan iacman:reconcile-gone :key --force',
    'done' => ':count ressource(s) marquée(s) décommissionnée(s).',
    'would_mark' => ':count ressource(s) seraient marquées décommissionnées, rien n\'a été écrit.',
];
