<?php

namespace Acme\Sample;

use IacMan\Contracts\ClientSource;
use IacMan\Data\DiscoveredClient;
use IacMan\Data\InstanceConfig;

/** Two fictitious clients. A real source would call its API with the instance token. */
final class AcmeSampleClientSource implements ClientSource
{
    public function __construct(private readonly InstanceConfig $instance) {}

    public function key(): string
    {
        return 'acme_sample';
    }

    public function clients(): iterable
    {
        // require() throws when the token is empty, so a misconfigured instance fails loudly.
        $this->instance->require('TOKEN');

        yield new DiscoveredClient('sample-1', 'Example Bakery', email: 'bakery@example.com', city: 'Springfield');
        yield new DiscoveredClient('sample-2', 'Sample Garage', registrationNumber: '000000000');
    }
}
