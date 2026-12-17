<?php

return [
    'navigation' => 'Servers',
    'model' => 'server',
    'plural' => 'servers',
    'fields' => [
        'name' => 'Name',
        'hostname' => 'Hostname',
        'reverse_dns' => 'Reverse DNS',
        'os' => 'Operating system',
        'service_type' => 'Service',
        'decommission_at' => 'Planned decommission',
        'lifecycle' => 'Lifecycle',
        'ports_services' => 'Ports and services',
        'notes' => 'Notes',
        'resources' => 'Resources',
        'cost' => 'Monthly cost',
    ],
    'lifecycle' => [
        'active' => 'Active',
        'to_decommission' => 'To decommission',
        'archived' => 'Archived',
        'terminated' => 'Terminated',
    ],
    'cost' => [
        'none' => 'No priced resource',
    ],
    'relations' => [
        'resources' => 'Resources',
        'hosted' => 'Hosted applications',
    ],
];
