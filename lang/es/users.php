<?php

return [
    'navigation' => 'Usuarios',
    'model' => 'usuario',
    'plural' => 'usuarios',
    'you' => 'Usted',
    'fields' => [
        'name' => 'Nombre',
        'email' => 'Correo electrónico',
        'password' => 'Contraseña',
        'locale' => 'Idioma',
        'created_at' => 'Creado',
    ],
    'locale' => [
        'auto' => 'Navegador',
    ],
    'help' => [
        'password_new' => 'Al menos :length caracteres.',
        'password_keep' => 'Déjelo vacío para conservar la contraseña actual.',
    ],
    'command' => [
        'invalid_email' => 'No es una dirección de correo válida.',
        'unknown' => 'Ninguna cuenta tiene la dirección :email.',
        'exists' => 'La cuenta :email ya existe. Use --reset para darle una contraseña nueva.',
        'both_sources' => ':variable y :file están definidas a la vez, conserve solo una.',
        'file_unreadable' => 'El archivo indicado por :file falta, no se puede leer o está vacío.',
        'no_password' => 'Sin contraseña: defina :variable o :file, o ejecute el comando en un terminal para que se la pida.',
        'prompt' => 'Contraseña',
        'confirm' => 'Confirme la contraseña',
        'mismatch' => 'Las dos contraseñas no coinciden.',
        'too_short' => 'La contraseña debe tener al menos :length caracteres.',
        'created' => 'Cuenta :email creada.',
        'reset' => 'Nueva contraseña definida para :email.',
    ],
];
