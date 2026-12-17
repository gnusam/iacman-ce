<?php

namespace Tests\Fixtures;

use IacMan\Contracts\ClientSource;
use IacMan\Data\DiscoveredClient;

/** A client source whose list, or failure, is whatever the closure returns or throws. */
class ClosureClientSource implements ClientSource
{
    /** @param \Closure(): iterable<DiscoveredClient> $clients */
    public function __construct(private readonly string $key, private readonly \Closure $clients) {}

    public function key(): string
    {
        return $this->key;
    }

    public function clients(): iterable
    {
        return ($this->clients)();
    }
}
