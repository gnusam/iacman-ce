<?php

namespace IacMan\Contracts;

use IacMan\Data\DiscoveredResource;

interface Collector
{
    /**
     * @return list<DiscoveredResource> Throws on any partial or failed response.
     */
    public function discover(): array;
}
