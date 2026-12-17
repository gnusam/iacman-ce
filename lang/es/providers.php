<?php

return [
    'navigation' => 'Proveedores',
    'model' => 'proveedor',
    'plural' => 'proveedores',
    'never_collected' => 'Nunca recopilado',
    'fields' => [
        'key' => 'Clave',
        'kind' => 'Integración',
        'label' => 'Etiqueta',
        'account' => 'Cuenta',
        'enabled' => 'Recopilado',
        'billable' => 'Facturado',
        'resources' => 'Recursos',
        'last_collected_at' => 'Última recopilación',
    ],
    'help' => [
        'account' => 'Una nota para distinguir las cuentas de una misma integración. Nunca una credencial: esas se quedan en el entorno.',
        'enabled' => 'Desactivado, el proveedor se omite en la recopilación y en la detección de recursos desaparecidos.',
        'billable' => 'Desactivado, un recurso sin coste se lee como "no facturado por este proveedor", no como un coste desconocido.',
    ],
];
