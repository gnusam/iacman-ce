<?php

namespace IacMan\Contracts;

use IacMan\Data\InstanceConfig;

interface CollectorIntegration extends Integration
{
    public function collector(InstanceConfig $instance): Collector;

    /** Whether the provider invoices us, hence whether its resources carry a cost. */
    public function billable(): bool;
}
