<?php

namespace Tests\Feature;

use IacMan\Support\IntegrationRegistry;
use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\FakeIntegration;
use Tests\Fixtures\TwoFieldsIntegration;
use Tests\TestCase;

class DoctorTest extends TestCase
{
    /** Stands for a secret: it must never reach the output. */
    private const CANARY = 'canary-value';

    /** @var list<string> */
    private array $variables = [];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->variables as $name) {
            unset($_SERVER[$name]);
        }
        array_map(unlink(...), $this->files);

        parent::tearDown();
    }

    public function test_it_prints_one_line_per_instance(): void
    {
        $this->install([FakeIntegration::class, TwoFieldsIntegration::class]);
        $this->env(['FAKE_TOKEN' => self::CANARY, 'TWOF_INSTANCES' => 'default,second', 'TWOF_USER' => 'someone', 'TWOF_SECOND_USER' => 'someone', 'TWOF_SECOND_PASSWORD' => self::CANARY]);

        $output = $this->runDoctor();

        $this->assertMatchesRegularExpression('/^fake +default +configured$/m', $output);
        $this->assertMatchesRegularExpression('/^two_fields +default +incomplete +missing: TWOF_PASSWORD$/m', $output);
        $this->assertMatchesRegularExpression('/^two_fields +second +configured$/m', $output);
        $this->assertStringContainsString('Installed integrations: 2. Configured instances: 2.', $output);
    }

    public function test_an_incomplete_instance_gives_exit_code_1(): void
    {
        $this->install([TwoFieldsIntegration::class]);
        $this->env(['TWOF_USER' => 'someone']);

        $this->assertSame(1, $this->runDoctorStatus());
    }

    public function test_an_integration_nobody_configured_is_listed_and_is_not_a_failure(): void
    {
        $this->install([FakeIntegration::class, TwoFieldsIntegration::class]);
        $this->env(['FAKE_TOKEN' => 'a-value']);

        $output = $this->runDoctor($status);

        $this->assertSame(0, $status);
        $this->assertMatchesRegularExpression('/^two_fields +default +not configured +missing: TWOF_USER, TWOF_PASSWORD$/m', $output);
    }

    public function test_a_variable_error_gives_exit_code_1_without_quoting_the_value(): void
    {
        $this->install([TwoFieldsIntegration::class]);
        $this->env(['TWOF_INSTANCES' => '{"password":"'.self::CANARY.'"}']);

        $output = $this->runDoctor($status);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('TWOF_INSTANCES must be a comma-separated list', $output);
        $this->assertStringNotContainsString(self::CANARY, $output);
    }

    public function test_a_secret_never_appears_in_the_output(): void
    {
        $file = $this->secretFile(self::CANARY."\n");
        $this->install([FakeIntegration::class, TwoFieldsIntegration::class]);
        $this->env([
            'FAKE_TOKEN_FILE' => $file,
            'TWOF_PASSWORD' => self::CANARY,
            'TWOF_INSTANCES' => 'default,other',
            'TWOF_OTHER_PASSWORD_FILE' => $file,
        ]);

        foreach (['', '--env-example'] as $option) {
            $this->assertStringNotContainsString(self::CANARY, $this->runDoctor($status, $option), "output of iacman:doctor {$option}");
        }
    }

    public function test_a_file_variable_that_cannot_be_read_is_an_error_naming_the_variable(): void
    {
        $this->install([FakeIntegration::class]);
        $this->env(['FAKE_TOKEN_FILE' => '/nonexistent/'.self::CANARY]);

        $output = $this->runDoctor($status);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('FAKE_TOKEN_FILE must be the absolute path of a readable file', $output);
        $this->assertStringNotContainsString(self::CANARY, $output);
    }

    public function test_env_example_prints_the_variables_of_every_installed_integration(): void
    {
        $this->install([FakeIntegration::class, TwoFieldsIntegration::class]);

        $output = $this->runDoctor($status, '--env-example');

        $this->assertSame(0, $status);
        $this->assertStringContainsString('# Fake', $output);
        $this->assertStringContainsString('# FAKE_TOKEN=  # secret', $output);
        $this->assertStringContainsString('# TWOF_USER=', $output);
        $this->assertStringContainsString('# TWOF_PASSWORD=  # secret', $output);
        $this->assertStringContainsString('# TWOF_REGION=  # optional, default: eu', $output);
        $this->assertStringContainsString('TWOF_INSTANCES=default,second', $output);
        $this->assertStringNotContainsString('FAKE_INSTANCES', $output, 'a single-account integration has no instance hint');
    }

    public function test_it_says_so_when_nothing_is_installed(): void
    {
        $output = $this->runDoctor($status);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('No integration is installed.', $output);
    }

    public function test_the_report_follows_the_application_language(): void
    {
        $this->install([TwoFieldsIntegration::class]);
        $this->env(['TWOF_USER' => 'someone']);

        app()->setLocale('es');
        $this->assertStringContainsString('incompleta  falta: TWOF_PASSWORD', $this->runDoctor());

        app()->setLocale('fr');
        $this->assertStringContainsString("incompl\u{E8}te  manquant : TWOF_PASSWORD", $this->runDoctor());
    }

    /** @param  list<class-string>  $integrations */
    private function install(array $integrations): void
    {
        $this->app->tag($integrations, IntegrationRegistry::TAG);
        $this->app->forgetInstance(IntegrationRegistry::class);
    }

    private function runDoctor(?int &$status = null, string $option = ''): string
    {
        $status = Artisan::call('iacman:doctor', $option === '' ? [] : [$option => true]);

        return Artisan::output();
    }

    private function runDoctorStatus(): int
    {
        $this->runDoctor($status);

        return $status;
    }

    /** @param  array<string, string>  $variables */
    private function env(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->variables[] = $name;
            $_SERVER[$name] = $value;
        }
    }

    private function secretFile(string $content): string
    {
        $this->files[] = $path = (string) tempnam(sys_get_temp_dir(), 'iacman-secret-');
        file_put_contents($path, $content);

        return $path;
    }
}
