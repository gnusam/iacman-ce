<?php

namespace App\Console\Commands;

use IacMan\Contracts\Integration;
use IacMan\Support\EnvInstanceResolver;
use IacMan\Support\IntegrationRegistry;
use Illuminate\Console\Command;

/**
 * Reports which integrations are installed and how the environment configures them.
 * It names variables, never a value: a secret may sit in any of them.
 */
class Doctor extends Command
{
    protected $signature = 'iacman:doctor {--env-example : Print a template of the environment variables of every installed integration}';

    protected $description = 'Show the installed integrations, their instances and the environment variables they miss';

    public function handle(IntegrationRegistry $registry, EnvInstanceResolver $resolver): int
    {
        $integrations = $registry->installed();

        if ($this->option('env-example')) {
            $this->printEnvExample($integrations);

            return self::SUCCESS;
        }

        if ($integrations === []) {
            $this->line(__('doctor.none'));

            return self::SUCCESS;
        }

        $failed = false;
        $active = 0;
        $lines = [];
        $problems = [];

        foreach ($integrations as $integration) {
            $report = $resolver->inspect($integration);

            foreach ($report['instances'] as $instance) {
                $active += $instance['status'] === 'configured' ? 1 : 0;
                $failed = $failed || $instance['status'] === 'incomplete';
                $lines[] = $this->describe($integration, $instance['name'], $instance['status'], $instance['missing']);
            }

            foreach ($report['errors'] as $error) {
                $problems[] = "{$integration->key()}: {$error}";
            }
        }

        $this->line(__('doctor.summary', ['installed' => count($integrations), 'instances' => $active]));
        array_map($this->line(...), $lines);

        if ($problems !== []) {
            $this->newLine();
            $this->line(__('doctor.errors'));
            array_map(fn (string $problem) => $this->line("  {$problem}"), $problems);
        }

        $this->newLine();
        $failed = $failed || $problems !== [];
        $this->line(__($failed ? 'doctor.failed' : 'doctor.healthy'));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param  list<string>  $missing */
    private function describe(Integration $integration, string $instance, string $status, array $missing): string
    {
        $line = sprintf('%-16s %-12s %s', $integration->key(), $instance, __("doctor.status.{$status}"));

        return $missing === [] ? $line : $line.'  '.__('doctor.missing', ['variables' => implode(', ', $missing)]);
    }

    /** @param  list<Integration>  $integrations */
    private function printEnvExample(array $integrations): void
    {
        foreach ($integrations as $integration) {
            $this->line("# {$integration->label()}");

            foreach ($integration->envFields() as $field) {
                $notes = array_filter([
                    $field->secret ? __('doctor.example.secret') : null,
                    $field->required ? null : __('doctor.example.optional'),
                    ! $field->secret && $field->default !== null ? __('doctor.example.default', ['value' => $field->default]) : null,
                ]);
                $suffix = $notes === [] ? '' : '  # '.implode(', ', $notes);
                $this->line("# {$integration->envPrefix()}_{$field->name}={$suffix}");
            }

            if ($integration->multiInstance()) {
                $this->line('# '.__('doctor.example.instances', ['prefix' => $integration->envPrefix()]));
            }
            $this->newLine();
        }
    }
}
