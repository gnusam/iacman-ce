<?php

namespace IacMan\Data;

/** @experimental Outside semver, see SalesSource. */
final readonly class SalesLine
{
    public function __construct(
        public string $id,
        public string $clientExternalId,
        public string $documentNumber,
        public \DateTimeImmutable $date,
        public string $label,
        public ?string $itemCode,
        public float $quantity,
        public float $amountExclTax,
        public string $currency,
        public bool $isCreditNote,
    ) {}
}
