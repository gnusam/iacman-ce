<?php

use Illuminate\Support\Env;

require __DIR__.'/../vendor/autoload.php';

// RefreshDatabase runs migrate:fresh: never let it reach a database that is not a test one.
$database = (string) Env::get('DB_DATABASE');
if (! str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refusing to run the tests: DB_DATABASE is \"{$database}\", expected a name ending in _test.\n");
    exit(1);
}
