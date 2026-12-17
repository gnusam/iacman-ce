<?php

return [
    'navigation' => 'Servidores',
    'model' => 'servidor',
    'plural' => 'servidores',
    'fields' => [
        'name' => 'Nombre',
        'hostname' => 'Nombre de host',
        'reverse_dns' => 'DNS inverso',
        'os' => 'Sistema operativo',
        'service_type' => 'Servicio',
        'decommission_at' => 'Baja prevista',
        'lifecycle' => 'Ciclo de vida',
        'ports_services' => 'Puertos y servicios',
        'notes' => 'Notas',
        'resources' => 'Recursos',
        'cost' => 'Coste mensual',
    ],
    'lifecycle' => [
        'active' => 'Activo',
        'to_decommission' => 'Por dar de baja',
        'archived' => 'Archivado',
        'terminated' => 'Terminado',
    ],
    'cost' => [
        'none' => 'Ningún recurso con coste',
    ],
    'relations' => [
        'resources' => 'Recursos',
        'hosted' => 'Aplicaciones alojadas',
    ],
];
