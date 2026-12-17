<?php

namespace IacMan\Contracts;

use IacMan\Data\DiscoveredClient;

interface ClientSource
{
    /** Value of clients.source. */
    public function key(): string;

    /** @return iterable<DiscoveredClient> */
    public function clients(): iterable;
}
