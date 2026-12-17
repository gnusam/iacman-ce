<?php

namespace Tests\Fixtures;

use Illuminate\Console\Command;

class FakeCommand extends Command
{
    protected $signature = 'fake:ping';

    protected $description = 'Test fixture of an integration command.';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
