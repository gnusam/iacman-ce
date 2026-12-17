<?php

return [
    'force_needs_provider' => '--force needs the key of one provider: it must not cover an outage at another one.',
    'stale' => ':key: no successful collection in the last :hours hours, skipped.',
    'gone' => ':key: :name (:type) not returned since :date.',
    'breaker' => ':key: the last collection missed :gone of :active active resources, none was marked. If they are really gone: php artisan iacman:reconcile-gone :key --force',
    'type_breaker' => ':key: the last collection returned no :type at all, the :gone active ones were not marked. If they are really gone: php artisan iacman:reconcile-gone :key --force',
    'done' => ':count resource(s) marked as decommissioned.',
    'would_mark' => ':count resource(s) would be marked as decommissioned, nothing was written.',
];
