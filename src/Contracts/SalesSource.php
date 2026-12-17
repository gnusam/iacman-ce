<?php

namespace IacMan\Contracts;

use IacMan\Data\SalesLine;

/**
 * @experimental Outside semver until the kernel has a consumer (v0.2).
 */
interface SalesSource
{
    public function key(): string;

    public function isReachable(): bool;

    /** @return iterable<SalesLine> */
    public function linesForClient(string $clientExternalId, \DateTimeImmutable $since): iterable;
}
