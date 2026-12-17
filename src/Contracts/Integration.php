<?php

namespace IacMan\Contracts;

use IacMan\Data\EnvField;

/**
 * An integration declared to the kernel registry, either shipped in app/Integrations
 * or provided by a Composer package (tag `iacman.integrations` in its service provider).
 */
interface Integration
{
    /** [a-z][a-z0-9_]*, unique; for a collector it is the value of providers.kind. */
    public function key(): string;

    /** Translated label. */
    public function label(): string;

    /** Environment variable prefix, for example 'HCLOUD'. */
    public function envPrefix(): string;

    /** @return list<EnvField> */
    public function envFields(): array;

    public function multiInstance(): bool;

    /** Called only when at least one instance is configured. No SQL query, no network call. */
    public function boot(IntegrationContext $context): void;
}
