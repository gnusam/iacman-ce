<?php

namespace IacMan\Data;

/** One environment variable of an integration, without its prefix (`TOKEN` for `HCLOUD_TOKEN`). */
final readonly class EnvField
{
    public function __construct(
        public string $name,
        public bool $secret = false,
        public bool $required = true,
        public ?string $default = null,
    ) {}
}
