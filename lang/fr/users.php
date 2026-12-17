<?php

return [
    'navigation' => 'Utilisateurs',
    'model' => 'utilisateur',
    'plural' => 'utilisateurs',
    'you' => 'Vous',
    'fields' => [
        'name' => 'Nom',
        'email' => 'E-mail',
        'password' => 'Mot de passe',
        'locale' => 'Langue',
        'created_at' => 'Créé le',
    ],
    'locale' => [
        'auto' => 'Navigateur',
    ],
    'help' => [
        'password_new' => 'Au moins :length caractères.',
        'password_keep' => 'Laissez vide pour conserver le mot de passe actuel.',
    ],
    'command' => [
        'invalid_email' => 'Ce n\'est pas une adresse e-mail valide.',
        'unknown' => 'Aucun compte n\'a l\'adresse :email.',
        'exists' => 'Le compte :email existe déjà. Utilisez --reset pour lui donner un nouveau mot de passe.',
        'both_sources' => ':variable et :file sont toutes deux définies, n\'en gardez qu\'une.',
        'file_unreadable' => 'Le fichier désigné par :file est absent, illisible ou vide.',
        'no_password' => 'Aucun mot de passe : définissez :variable ou :file, ou lancez la commande dans un terminal pour qu\'elle vous le demande.',
        'prompt' => 'Mot de passe',
        'confirm' => 'Confirmez le mot de passe',
        'mismatch' => 'Les deux mots de passe diffèrent.',
        'too_short' => 'Le mot de passe doit compter au moins :length caractères.',
        'created' => 'Compte :email créé.',
        'reset' => 'Nouveau mot de passe défini pour :email.',
    ],
];
