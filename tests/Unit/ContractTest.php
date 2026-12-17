<?php

namespace Tests\Unit;

use IacMan\Contracts\ClientSource;
use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\DescribesAccount;
use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Contracts\SalesSource;
use IacMan\Data\DiscoveredClient;
use IacMan\Data\DiscoveredResource;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;
use IacMan\Data\SalesLine;
use IacMan\Support\RawRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Freezes the public extension contracts: any change to a signature must be deliberate.
 */
class ContractTest extends TestCase
{
    /**
     * @return array<string, array{class-string, list<string>}>
     */
    public static function interfaces(): array
    {
        return [
            'Integration' => [Integration::class, [
                'key(): string',
                'label(): string',
                'envPrefix(): string',
                'envFields(): array',
                'multiInstance(): bool',
                'boot(IacMan\Contracts\IntegrationContext $context): void',
            ]],
            'CollectorIntegration' => [CollectorIntegration::class, [
                'collector(IacMan\Data\InstanceConfig $instance): IacMan\Contracts\Collector',
                'billable(): bool',
            ]],
            'Collector' => [Collector::class, [
                'discover(): array',
            ]],
            'DescribesAccount' => [DescribesAccount::class, [
                'account(): array',
            ]],
            'ClientSource' => [ClientSource::class, [
                'key(): string',
                'clients(): iterable',
            ]],
            'SalesSource' => [SalesSource::class, [
                'key(): string',
                'isReachable(): bool',
                'linesForClient(string $clientExternalId, DateTimeImmutable $since): iterable',
            ]],
            'IntegrationContext' => [IntegrationContext::class, [
                'instances(): array',
                'commands(array $commandClasses): void',
                'schedule(Closure $callback): void',
                'filamentPlugin(Filament\Contracts\Plugin $plugin): void',
                'replaceResource(string $kernelResource, string $replacement): void',
                'resourceType(string $key, string $labelKey, string $icon, string $color): void',
                'resourceFilter(Closure $filter): void',
                'clientSource(IacMan\Contracts\ClientSource $source): void',
                'salesSource(IacMan\Contracts\SalesSource $source): void',
            ]],
        ];
    }

    /**
     * @param  class-string  $interface
     * @param  list<string>  $expected
     */
    #[DataProvider('interfaces')]
    public function test_interface_signatures_are_frozen(string $interface, array $expected): void
    {
        $reflection = new \ReflectionClass($interface);
        $this->assertTrue($reflection->isInterface());

        $actual = array_map(
            fn (\ReflectionMethod $method) => $this->signature($method),
            array_values(array_filter(
                $reflection->getMethods(),
                fn (\ReflectionMethod $method) => $method->getDeclaringClass()->getName() === $interface,
            )),
        );

        $this->assertSame($expected, $actual);
    }

    public function test_collector_integration_extends_integration(): void
    {
        $this->assertTrue(is_subclass_of(CollectorIntegration::class, Integration::class));
    }

    /**
     * @return array<string, array{class-string, list<string>}>
     */
    public static function dataObjects(): array
    {
        return [
            'EnvField' => [EnvField::class, [
                '__construct(string $name, bool $secret = false, bool $required = true, ?string $default = null)',
            ]],
            'InstanceConfig' => [InstanceConfig::class, [
                '__construct(string $integration, string $name, array $values, array $secretFields)',
                'get(string $field): ?string',
                'require(string $field): string',
                'providerKey(): string',
                '__debugInfo(): array',
                '__serialize(): array',
            ]],
            'DiscoveredResource' => [DiscoveredResource::class, [
                '__construct(string $externalId, string $type, string $name, ?string $status = null, ?string $region = null, ?string $ipv4 = null, ?string $ipv6 = null, array $specs = [], ?float $monthlyCost = null, ?string $currency = null, ?string $costSource = null, array $raw = [], ?string $hostedOnServer = null)',
                'fromArray(array $item): self',
                'toAttributes(): array',
            ]],
            'DiscoveredClient' => [DiscoveredClient::class, [
                '__construct(string $externalId, string $name, bool $active = true, ?string $email = null, ?string $phone = null, ?string $address = null, ?string $zip = null, ?string $city = null, ?string $registrationNumber = null)',
            ]],
            'SalesLine' => [SalesLine::class, [
                '__construct(string $id, string $clientExternalId, string $documentNumber, DateTimeImmutable $date, string $label, ?string $itemCode, float $quantity, float $amountExclTax, string $currency, bool $isCreditNote)',
            ]],
        ];
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $expected
     */
    #[DataProvider('dataObjects')]
    public function test_data_objects_are_final_readonly_with_frozen_signatures(string $class, array $expected): void
    {
        $reflection = new \ReflectionClass($class);
        $this->assertTrue($reflection->isFinal(), "{$class} must be final");
        $this->assertTrue($reflection->isReadOnly(), "{$class} must be readonly");

        $actual = array_map(
            fn (\ReflectionMethod $method) => $this->signature($method),
            array_values(array_filter(
                $reflection->getMethods(\ReflectionMethod::IS_PUBLIC),
                fn (\ReflectionMethod $method) => $method->getDeclaringClass()->getName() === $class,
            )),
        );

        $this->assertSame($expected, $actual);
    }

    public function test_from_array_builds_a_resource_and_round_trips_through_attributes(): void
    {
        $resource = DiscoveredResource::fromArray([
            'external_id' => 'srv-1',
            'type' => 'cloud_server',
            'name' => 'web-1',
            'ipv4' => '192.0.2.10',
            'monthly_cost' => '4.5',
            'currency' => 'EUR',
            'raw' => ['id' => 1],
        ]);

        $this->assertSame('srv-1', $resource->externalId);
        $this->assertSame(4.5, $resource->monthlyCost);
        $this->assertSame('192.0.2.10', $resource->toAttributes()['ipv4']);
        $this->assertSame(['id' => 1], $resource->toAttributes()['raw']);
        $this->assertSame(
            ['external_id', 'type', 'name', 'status', 'region', 'ipv4', 'ipv6', 'specs', 'monthly_cost', 'currency', 'cost_source', 'raw'],
            array_keys($resource->toAttributes()),
        );
    }

    public function test_the_hosting_server_is_an_optional_name_that_is_not_a_resource_attribute(): void
    {
        $item = ['external_id' => 'a', 'type' => 'hosted_app', 'name' => 'b'];

        $this->assertNull(DiscoveredResource::fromArray($item)->hostedOnServer);
        $this->assertNull(DiscoveredResource::fromArray([...$item, 'hosted_on_server' => null])->hostedOnServer);
        $this->assertNull(DiscoveredResource::fromArray([...$item, 'hosted_on_server' => ''])->hostedOnServer);

        $resource = DiscoveredResource::fromArray([...$item, 'hosted_on_server' => 'web-1']);

        $this->assertSame('web-1', $resource->hostedOnServer);
        $this->assertArrayNotHasKey('hosted_on_server', $resource->toAttributes());
        $this->assertArrayNotHasKey('hosted_on_server_id', $resource->toAttributes());
    }

    public function test_from_array_rejects_an_unknown_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DiscoveredResource::fromArray(['external_id' => 'a', 'type' => 'vps', 'name' => 'b', 'cost' => 1]);
    }

    #[DataProvider('missingRequiredKeys')]
    public function test_from_array_rejects_a_missing_required_key(string $missing): void
    {
        $item = ['external_id' => 'a', 'type' => 'vps', 'name' => 'b'];
        unset($item[$missing]);

        $this->expectException(\InvalidArgumentException::class);

        DiscoveredResource::fromArray($item);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function missingRequiredKeys(): array
    {
        return ['external_id' => ['external_id'], 'type' => ['type'], 'name' => ['name']];
    }

    public function test_from_array_redacts_raw(): void
    {
        $resource = DiscoveredResource::fromArray([
            'external_id' => 'a',
            'type' => 'hosted_app',
            'name' => 'b',
            'raw' => ['id' => 7, 'env' => 'DB_PASSWORD=hunter2'],
        ]);

        $this->assertSame(['id' => 7], $resource->raw);
    }

    public function test_instance_config_masks_secrets_in_debug_output(): void
    {
        $config = new InstanceConfig('hetzner_robot', 'default', ['USER' => 'robot-user', 'PASSWORD' => 'hunter2'], ['PASSWORD']);

        $dump = print_r($config, true);

        $this->assertStringNotContainsString('hunter2', $dump);
        $this->assertStringContainsString('***', $dump);
        $this->assertStringContainsString('robot-user', $dump);
        $this->assertSame('hunter2', $config->require('PASSWORD'));
    }

    public function test_instance_config_refuses_serialization(): void
    {
        $config = new InstanceConfig('gandi', 'default', ['TOKEN' => 'hunter2'], ['TOKEN']);

        $this->expectException(\LogicException::class);

        serialize($config);
    }

    public function test_instance_config_require_throws_on_an_empty_field(): void
    {
        $config = new InstanceConfig('gandi', 'default', ['TOKEN' => '', 'SHARING_ID' => null], ['TOKEN']);

        $this->assertNull($config->get('TOKEN'));
        $this->assertNull($config->get('SHARING_ID'));
        $this->assertNull($config->get('MISSING'));

        $this->expectException(\LogicException::class);

        $config->require('TOKEN');
    }

    public function test_provider_key_follows_the_instance_name(): void
    {
        $this->assertSame('hetzner-cloud', (new InstanceConfig('hetzner_cloud', 'default', [], []))->providerKey());
        $this->assertSame('gandi-2', (new InstanceConfig('gandi', '2', [], []))->providerKey());
        $this->assertSame('hetzner-robot-main', (new InstanceConfig('hetzner_robot', 'main', [], []))->providerKey());
    }

    public function test_redactor_removes_a_nested_env_key(): void
    {
        $clean = RawRedactor::redact([
            'id' => 12,
            'name' => 'app',
            'settings' => ['replicas' => 2, 'env' => ['A' => 'b'], 'deep' => ['apiToken' => 'x', 'ok' => true]],
            'list' => [['id' => 1, 'password' => 'p'], ['id' => 2]],
        ]);

        $this->assertSame([
            'id' => 12,
            'name' => 'app',
            'settings' => ['replicas' => 2, 'deep' => ['ok' => true]],
            'list' => [['id' => 1], ['id' => 2]],
        ], $clean);
    }

    public function test_redactor_truncates_an_oversized_payload(): void
    {
        $raw = [];
        for ($i = 0; $i < 200; $i++) {
            $raw["item{$i}"] = str_repeat('x', 1000);
        }

        $clean = RawRedactor::redact($raw);

        $this->assertLessThanOrEqual(65536, strlen((string) json_encode($clean)));
        $this->assertTrue($clean['_truncated']);
        $this->assertArrayHasKey('item0', $clean);
    }

    private function signature(\ReflectionMethod $method): string
    {
        $parameters = array_map(function (\ReflectionParameter $parameter): string {
            $text = $parameter->getType().' $'.$parameter->getName();
            if ($parameter->isDefaultValueAvailable()) {
                $default = $parameter->getDefaultValue();
                $text .= ' = '.($default === [] ? '[]' : strtolower(var_export($default, true)));
            }

            return $text;
        }, $method->getParameters());

        $return = $method->getReturnType();

        return $method->getName().'('.implode(', ', $parameters).')'.($return === null ? '' : ': '.$return);
    }
}
