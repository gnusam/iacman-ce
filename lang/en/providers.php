<?php

return [
    'navigation' => 'Providers',
    'model' => 'provider',
    'plural' => 'providers',
    'never_collected' => 'Never collected',
    'fields' => [
        'key' => 'Key',
        'kind' => 'Integration',
        'label' => 'Label',
        'account' => 'Account',
        'enabled' => 'Collected',
        'billable' => 'Billed',
        'resources' => 'Resources',
        'last_collected_at' => 'Last collection',
    ],
    'help' => [
        'account' => 'A note to tell accounts of the same integration apart. Never a credential: those stay in the environment.',
        'enabled' => 'Off, the provider is skipped by the collection and by the detection of disappeared resources.',
        'billable' => 'Off, a resource without a cost is read as "not billed by this provider", not as an unknown cost.',
    ],
];
