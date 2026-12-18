<?php

namespace Tests\Unit;

use IacMan\Contracts\Integration;
use IacMan\Contracts\IntegrationContext;
use IacMan\Data\EnvField;
use IacMan\Data\InstanceConfig;
use IacMan\Support\EnvInstanceResolver;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Tests\TestCase;

class EnvInstanceResolverTest extends TestCase
{
    /** Stands for a secret: no message, dump or log may ever contain it. */
    private const CANARY = 'canary-value';

    /** @var list<string> */
    private array $variables = [];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->variables as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        array_map(unlink(...), array_filter($this->files, is_file(...)));

        parent::tearDown();
    }

    public function test_the_default_instance_needs_no_list(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY]);

        $instances = $this->resolver()->resolve(self::integration());

        $this->assertCount(1, $instances);
        $this->assertSame('default', $instances[0]->name);
        $this->assertSame('acme-cloud', $instances[0]->providerKey());
        $this->assertSame('https://api.example.com', $instances[0]->require('URL'));
        $this->assertSame(self::CANARY, $instances[0]->require('TOKEN'));
        $this->assertSame('eu', $instances[0]->get('REGION'), 'the default of an optional field applies');
        $this->assertNull($instances[0]->get('PROXY'));
    }

    public function test_named_instances_each_read_their_own_variables(): void
    {
        $this->env([
            'ACME_INSTANCES' => 'default, 2,north-west',
            'ACME_URL' => 'https://one.example.com', 'ACME_TOKEN' => 'one',
            'ACME_2_URL' => 'https://two.example.com', 'ACME_2_TOKEN' => 'two',
            'ACME_NORTH_WEST_URL' => 'https://three.example.com', 'ACME_NORTH_WEST_TOKEN' => 'three', 'ACME_NORTH_WEST_REGION' => 'us',
        ]);

        $instances = $this->resolver()->resolve(self::integration());

        $this->assertSame(
            [['acme-cloud', 'one', 'eu'], ['acme-cloud-2', 'two', 'eu'], ['acme-cloud-north-west', 'three', 'us']],
            array_map(fn (InstanceConfig $c) => [$c->providerKey(), $c->get('TOKEN'), $c->get('REGION')], $instances),
        );
    }

    public function test_an_instance_never_falls_back_on_the_variables_of_another(): void
    {
        $this->env(['ACME_INSTANCES' => 'second', 'ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY]);

        $report = $this->resolver()->inspect(self::integration());

        $this->assertSame([], $this->resolver()->resolve(self::integration()));
        $this->assertSame('incomplete', $report['instances'][0]['status']);
        $this->assertSame(['ACME_SECOND_URL', 'ACME_SECOND_TOKEN'], $report['instances'][0]['missing']);
    }

    /** PHP exposes the environment differently depending on the SAPI and variables_order. */
    #[TestWith(['server'])]
    #[TestWith(['env'])]
    #[TestWith(['getenv'])]
    public function test_each_environment_source_is_read(string $source): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY], $source);

        $this->assertSame(self::CANARY, $this->resolver()->resolve(self::integration())[0]->require('TOKEN'));
    }

    public function test_the_environment_is_read_again_on_every_call(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => 'before']);
        $resolver = $this->resolver();
        $this->assertSame('before', $resolver->resolve(self::integration())[0]->get('TOKEN'));

        $this->env(['ACME_TOKEN' => 'after']);
        $this->assertSame('after', $resolver->resolve(self::integration())[0]->get('TOKEN'));
    }

    public function test_a_file_variant_is_read_and_trimmed(): void
    {
        $this->env([
            'ACME_INSTANCES' => 'default,second',
            'ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => '', 'ACME_TOKEN_FILE' => $this->secretFile("  first-secret\r\n\n"),
            'ACME_SECOND_URL' => 'https://api.example.com', 'ACME_SECOND_TOKEN_FILE' => $this->secretFile('second secret'),
        ]);

        $this->assertSame(
            ['first-secret', 'second secret'],
            array_map(fn (InstanceConfig $c) => $c->get('TOKEN'), $this->resolver()->resolve(self::integration())),
        );
    }

    public function test_an_empty_file_counts_as_a_missing_variable(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN_FILE' => $this->secretFile("\n"), 'ACME_REGION_FILE' => $this->secretFile('')]);

        $this->assertSame(
            ['instances' => [['name' => 'default', 'status' => 'incomplete', 'config' => null, 'missing' => ['ACME_TOKEN']]], 'errors' => []],
            $this->resolver()->inspect(self::integration()),
        );
    }

    /** The path itself may be the secret, pasted in the wrong variable. */
    #[TestWith([self::CANARY])]
    #[TestWith(['/nonexistent/'.self::CANARY])]
    #[TestWith(['/tmp'])]
    #[TestWith(['php://memory'])]
    #[TestWith(['composer.json'])]
    public function test_an_unusable_file_is_reported_without_its_path(string $path): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN_FILE' => $path]);

        $report = $this->resolver()->inspect(self::integration());

        $this->assertSame(['ACME_TOKEN_FILE must be the absolute path of a readable file.'], $report['errors']);
        $this->assertSame(['ACME_TOKEN'], $report['instances'][0]['missing']);
        $this->assertNull($report['instances'][0]['config']);
    }

    public function test_an_unusable_optional_file_is_not_ignored(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY, 'ACME_PROXY_FILE' => '/nonexistent/proxy']);

        $report = $this->resolver()->inspect(self::integration());

        $this->assertSame('incomplete', $report['instances'][0]['status']);
        $this->assertSame([], $report['instances'][0]['missing']);
        $this->assertSame(['ACME_PROXY_FILE must be the absolute path of a readable file.'], $report['errors']);
    }

    public function test_a_variable_and_its_file_variant_are_exclusive(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY, 'ACME_TOKEN_FILE' => $this->secretFile('other-'.self::CANARY)]);

        $report = $this->resolver()->inspect(self::integration());

        $this->assertSame(['Set either ACME_TOKEN or ACME_TOKEN_FILE, not both.'], $report['errors']);
        $this->assertSame([], $this->resolver()->resolve(self::integration()));
    }

    public function test_an_incomplete_instance_names_the_missing_variables_and_spares_the_others(): void
    {
        $this->env([
            'ACME_INSTANCES' => 'default,second',
            'ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY,
            'ACME_SECOND_TOKEN' => self::CANARY, 'ACME_SECOND_URL' => '  ',
        ]);

        $report = $this->resolver()->inspect(self::integration());

        $this->assertSame(['configured', 'incomplete'], array_column($report['instances'], 'status'));
        $this->assertSame(['ACME_SECOND_URL'], $report['instances'][1]['missing']);
        $this->assertNull($report['instances'][1]['config']);
        $this->assertSame([], $report['errors']);
        $this->assertStringNotContainsString(self::CANARY, print_r($report, true).json_encode($report));
    }

    public function test_an_unused_integration_is_absent_unless_it_is_listed(): void
    {
        $this->env(['ACME_TOKEN' => '']);
        $this->assertSame(
            [['name' => 'default', 'status' => 'absent', 'config' => null, 'missing' => ['ACME_URL', 'ACME_TOKEN']]],
            $this->resolver()->inspect(self::integration())['instances'],
        );

        $this->env(['ACME_INSTANCES' => 'default']);
        $this->assertSame('incomplete', $this->resolver()->inspect(self::integration())['instances'][0]['status']);
    }

    #[DataProvider('invalidLists')]
    public function test_an_invalid_instance_list_is_rejected_as_a_whole(string $list): void
    {
        $this->env(['ACME_INSTANCES' => $list, 'ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY]);

        $report = $this->resolver()->inspect(self::integration());

        $this->assertSame([], $report['instances']);
        $this->assertCount(1, $report['errors']);
        $this->assertStringStartsWith('ACME_INSTANCES must be a comma-separated list of names', $report['errors'][0]);
        $this->assertStringNotContainsString(self::CANARY, $report['errors'][0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidLists(): array
    {
        return [
            'json' => ['[{"name":"main","url":"https://api.example.com","token":"a,'.self::CANARY.',b"}]'],
            'json of numbers' => ['[1,2,3]'],
            'uppercase' => ['default,Second'],
            'underscore' => ['north_west'],
            'leading hyphen' => ['-second'],
            'trailing comma' => ['default,'],
            'inner line break' => ["default,a\nb"],
            'space' => ['default second'],
        ];
    }

    #[TestWith(['second,second'])]
    #[TestWith(['default,db'])]
    public function test_instances_that_would_share_a_variable_are_rejected(string $list): void
    {
        $this->env(['ACME_INSTANCES' => $list, 'ACME_DB_HOST' => 'db.example.com', 'ACME_HOST' => 'www.example.com']);

        $report = $this->resolver()->inspect(self::integration([new EnvField('HOST'), new EnvField('DB_HOST')]));

        $this->assertSame([], $report['instances']);
        $this->assertStringContainsString('would both read ACME_', $report['errors'][0]);
    }

    public function test_a_single_instance_integration_refuses_a_list(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY]);
        $integration = self::integration(multiInstance: false);
        $this->assertCount(1, $this->resolver()->resolve($integration));

        $this->env(['ACME_INSTANCES' => 'default,second']);
        $this->assertSame(
            ['instances' => [], 'errors' => ['ACME_INSTANCES must be removed: this integration supports a single instance.']],
            $this->resolver()->inspect($integration),
        );
    }

    /** Env::get() returns booleans for these words, a config holds strings. */
    public function test_boolean_words_stay_strings(): void
    {
        $this->env(['ACME_URL' => 'true', 'ACME_TOKEN' => 'false']);

        $instance = $this->resolver()->resolve(self::integration())[0];

        $this->assertSame(['true', 'false'], [$instance->get('URL'), $instance->get('TOKEN')]);
    }

    /**
     * A request header `Token` becomes $_SERVER['HTTP_TOKEN'], basic auth fills PHP_AUTH_USER,
     * PHP_AUTH_PW and REMOTE_USER, the Content-Type header CONTENT_TYPE, the URL PATH_INFO and
     * QUERY_STRING: each family is refused, whatever follows it.
     */
    #[TestWith(['HTTP'])]
    #[TestWith(['HTTP_ACME'])]
    #[TestWith(['HTTPS'])]
    #[TestWith(['REMOTE_ACME'])]
    #[TestWith(['SERVER'])]
    #[TestWith(['REQUEST'])]
    #[TestWith(['CONTENT'])]
    #[TestWith(['QUERY'])]
    #[TestWith(['PATH'])]
    #[TestWith(['SCRIPT'])]
    #[TestWith(['DOCUMENT'])]
    #[TestWith(['AUTH'])]
    #[TestWith(['PHP'])]
    #[TestWith(['PHP_AUTH'])]
    #[TestWith(['SSL_CLIENT'])]
    #[TestWith(['REDIRECT_HTTP'])]
    #[TestWith(['ORIG_PATH'])]
    #[TestWith(['acme'])]
    #[TestWith([''])]
    public function test_an_unsafe_prefix_is_refused(string $prefix): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Integration acme_cloud: the environment prefix must');

        $this->resolver()->inspect(self::integration(prefix: $prefix));
    }

    #[TestWith(['HTTPBIN'])]
    #[TestWith(['SERVERLESS'])]
    #[TestWith(['ACME_SERVER'])]
    #[TestWith(['HETZNER_ROBOT'])]
    public function test_a_prefix_that_only_looks_like_a_request_family_is_accepted(string $prefix): void
    {
        $this->assertSame([], $this->resolver()->inspect(self::integration(prefix: $prefix))['errors']);
    }

    public function test_the_result_is_the_same_once_the_config_is_cached(): void
    {
        // A separate cache path: the one of the running application is left alone.
        $cache = $this->files[] = sys_get_temp_dir().'/iacman-config-'.bin2hex(random_bytes(6)).'.php';
        $env = [
            'APP_CONFIG_CACHE' => $cache,
            'ACME_INSTANCES' => 'default,second',
            'ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY,
            'ACME_SECOND_URL' => 'https://api.example.com', 'ACME_SECOND_TOKEN_FILE' => $this->secretFile('file-'.self::CANARY),
        ];
        $resolve = [PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $instances = $app->make(IacMan\Support\EnvInstanceResolver::class)->resolve(Tests\Unit\EnvInstanceResolverTest::integration());
            echo json_encode([
                'cached' => $app->configurationIsCached(),
                'tokens' => array_map(fn ($instance) => $instance->get('TOKEN'), $instances),
            ]);
            PHP];
        $tokens = [self::CANARY, 'file-'.self::CANARY];

        $this->runProcess([PHP_BINARY, 'artisan', 'config:cache'], $env);
        $this->assertFileExists($cache);
        $this->assertStringNotContainsString(self::CANARY, (string) file_get_contents($cache));
        $this->assertSame(['cached' => true, 'tokens' => $tokens], json_decode($this->runProcess($resolve, $env), true));

        $this->runProcess([PHP_BINARY, 'artisan', 'config:clear'], $env);
        $this->assertFileDoesNotExist($cache);
        $this->assertSame(['cached' => false, 'tokens' => $tokens], json_decode($this->runProcess($resolve, $env), true));
    }

    public function test_no_output_channel_shows_a_secret(): void
    {
        $this->env([
            'ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY,
            'ACME_PROXY' => 'http://'.self::CANARY.'@proxy.example.com:3128', 'ACME_REGION' => 'user:'.self::CANARY.'@proxy.example.com',
        ]);
        $instance = $this->resolver()->resolve(self::integration())[0];

        Log::channel('single')->getLogger()->setHandlers([$handler = new TestHandler]);
        Log::channel('single')->error('collect failed', ['instance' => $instance, 'exception' => $this->failure($instance)]);

        $outputs = [
            'print_r' => print_r($instance, true),
            'var_dump' => $this->capture(fn () => var_dump($instance)),
            'dd' => (string) (new CliDumper)->dump((new VarCloner)->cloneVar($instance), true),
            'var_export' => var_export($instance, true),
            'array cast' => print_r((array) $instance, true),
            'json_encode' => json_encode($instance),
            'log' => $handler->getRecords()[0]->formatted,
            'trace arguments' => print_r($this->failure($instance)->getTrace()[0], true),
        ];

        foreach ($outputs as $channel => $output) {
            $this->assertStringContainsString('default', $output, "{$channel} shows the instance name");
            $this->assertStringNotContainsString(self::CANARY, $output, "{$channel} leaks a secret");
        }
        $this->assertStringContainsString('https://api.example.com', $outputs['print_r']);
        $this->assertStringContainsString('http://***@proxy.example.com:3128', $outputs['print_r']);
    }

    public function test_a_resolved_instance_refuses_serialization_without_quoting_a_secret(): void
    {
        $this->env(['ACME_URL' => 'https://api.example.com', 'ACME_TOKEN' => self::CANARY]);

        try {
            serialize($this->resolver()->resolve(self::integration()));
            $this->fail('serialize() must throw.');
        } catch (\LogicException $e) {
            $this->assertStringNotContainsString(self::CANARY, (string) $e);
        }
    }

    /**
     * Public and static: the config cache test calls it from a separate process.
     *
     * @param  list<EnvField>|null  $fields
     */
    public static function integration(?array $fields = null, string $prefix = 'ACME', bool $multiInstance = true): Integration
    {
        $fields ??= [new EnvField('URL'), new EnvField('TOKEN', secret: true), new EnvField('REGION', required: false, default: 'eu'), new EnvField('PROXY', required: false)];

        return new class($fields, $prefix, $multiInstance) implements Integration
        {
            /** @param  list<EnvField>  $fields */
            public function __construct(private array $fields, private string $prefix, private bool $multiInstance) {}

            public function key(): string
            {
                return 'acme_cloud';
            }

            public function label(): string
            {
                return 'Acme Cloud';
            }

            public function envPrefix(): string
            {
                return $this->prefix;
            }

            public function envFields(): array
            {
                return $this->fields;
            }

            public function multiInstance(): bool
            {
                return $this->multiInstance;
            }

            public function boot(IntegrationContext $context): void {}
        };
    }

    private function resolver(): EnvInstanceResolver
    {
        return new EnvInstanceResolver;
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function env(array $variables, string $source = 'server'): void
    {
        foreach ($variables as $name => $value) {
            $this->variables[] = $name;
            match ($source) {
                'server' => $_SERVER[$name] = $value,
                'env' => $_ENV[$name] = $value,
                'getenv' => putenv("{$name}={$value}"),
            };
        }
    }

    private function secretFile(string $content): string
    {
        $this->files[] = $path = (string) tempnam(sys_get_temp_dir(), 'iacman-secret-');
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * An exception whose trace carries the constructor arguments of a failed instance. The
     * image sets zend.exception_ignore_args=On; it is switched off here to prove that
     * InstanceConfig does not depend on that safeguard.
     */
    private function failure(InstanceConfig $instance): \Throwable
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            new InstanceConfig('acme_cloud', 'default', [$instance->get('TOKEN')], new \stdClass);
        } catch (\TypeError $e) {
            return $e;
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    private function capture(\Closure $callback): string
    {
        ob_start();
        $callback();

        return (string) ob_get_clean();
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function runProcess(array $command, array $env): string
    {
        return (new Process($command, base_path(), $env))->mustRun()->getOutput();
    }
}
