<?php

return [
    'none' => 'No hay ninguna integración instalada.',
    'summary' => 'Integraciones instaladas: :installed. Instancias configuradas: :instances.',
    'status' => [
        'configured' => 'configurada',
        'incomplete' => 'incompleta',
        'absent' => 'sin configurar',
    ],
    'missing' => 'falta: :variables',
    'errors' => 'Errores de configuración:',
    'healthy' => 'Nada que corregir: toda instancia iniciada está completa.',
    'failed' => 'Hay que corregir algo: consulte las instancias incompletas y los errores indicados arriba.',
    'example' => [
        'secret' => 'secreto',
        'optional' => 'opcional',
        'default' => 'por defecto: :value',
        'instances' => 'Varias cuentas: defina :prefix_INSTANCES=default,second y después :prefix_SECOND_<CAMPO> para la segunda.',
    ],
];
