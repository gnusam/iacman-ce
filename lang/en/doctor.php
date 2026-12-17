<?php

return [
    'none' => 'No integration is installed.',
    'summary' => 'Installed integrations: :installed. Configured instances: :instances.',
    'status' => [
        'configured' => 'configured',
        'incomplete' => 'incomplete',
        'absent' => 'not configured',
    ],
    'missing' => 'missing: :variables',
    'errors' => 'Configuration errors:',
    'healthy' => 'Nothing to fix: every instance that was started is complete.',
    'failed' => 'Something needs fixing: see the incomplete instances and the errors above.',
    'example' => [
        'secret' => 'secret',
        'optional' => 'optional',
        'default' => 'default: :value',
        'instances' => 'Several accounts: set :prefix_INSTANCES=default,second, then :prefix_SECOND_<FIELD> for the second one.',
    ],
];
