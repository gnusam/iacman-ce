<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Behind a TLS reverse proxy, the X-Forwarded-* headers tell the scheme, host
    | and client address of a request. They are believed only when the request
    | comes from one of these proxies: comma-separated addresses or CIDR ranges,
    | or * for whatever peer connects. Unset, no proxy is trusted.
    |
    | Laravel's TrustProxies middleware reads this key on each request. Setting it
    | in bootstrap/app.php instead would read the environment before .env is
    | loaded, so a value there would be silently ignored.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
