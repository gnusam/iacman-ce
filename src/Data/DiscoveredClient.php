<?php

namespace IacMan\Data;

final readonly class DiscoveredClient
{
    public function __construct(
        public string $externalId,
        public string $name,
        public bool $active = true,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $address = null,
        public ?string $zip = null,
        public ?string $city = null,
        public ?string $registrationNumber = null,
    ) {}
}
