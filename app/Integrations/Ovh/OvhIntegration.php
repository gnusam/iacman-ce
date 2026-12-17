<?php

namespace App\Integrations\Ovh;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use IacMan\Contracts\Collector;
use IacMan\Contracts\CollectorIntegration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;
use Ovh\Api;

/**
 * OVH, one API key per account. Configured by OVH_APP_KEY, OVH_APP_SECRET and OVH_CONSUMER_KEY;
 * OVH_ENDPOINT picks the region (ovh-eu by default) and OVH_HTTP_PROXY routes the calls through
 * a proxy, for a consumer key that is restricted to one source address. Another account is another
 * instance (OVH_INSTANCES=default,second with OVH_SECOND_APP_KEY and the other OVH_SECOND_* variables).
 */
final class OvhIntegration implements CollectorIntegration
{
    private const TIMEOUT_SECONDS = 30;

    /**
     * @param  callable|null  $handler  a Guzzle handler that sends the requests instead of cURL: a test passes one that answers from memory
     */
    public function __construct(private readonly mixed $handler = null) {}

    public function key(): string
    {
        return 'ovh';
    }

    public function label(): string
    {
        return __('integration_ovh.label');
    }

    public function envPrefix(): string
    {
        return 'OVH';
    }

    public function envFields(): array
    {
        return [
            new EnvField('ENDPOINT', required: false, default: 'ovh-eu'),
            new EnvField('APP_KEY', secret: true),
            new EnvField('APP_SECRET', secret: true),
            new EnvField('CONSUMER_KEY', secret: true),
            new EnvField('HTTP_PROXY', required: false),
        ];
    }

    public function multiInstance(): bool
    {
        return true;
    }

    public function billable(): bool
    {
        return true;
    }

    public function boot(IntegrationContext $context): void
    {
        // Nothing to declare: the types it returns are the kernel's.
    }

    public function collector(InstanceConfig $instance): Collector
    {
        $options = ['timeout' => self::TIMEOUT_SECONDS, 'connect_timeout' => 5];

        if ($instance->get('HTTP_PROXY') !== null) {
            $options['proxy'] = $instance->get('HTTP_PROXY');
        }

        // HandlerStack::create() adds what makes an HTTP error an exception.
        $options['handler'] = HandlerStack::create($this->handler);

        return new OvhCollector(new Api(
            $instance->require('APP_KEY'),
            $instance->require('APP_SECRET'),
            $instance->require('ENDPOINT'),
            $instance->require('CONSUMER_KEY'),
            new Client($options),
        ));
    }
}
