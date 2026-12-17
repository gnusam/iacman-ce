<?php

namespace Tests\Fixtures;

use Filament\Contracts\Plugin;
use Filament\Panel;

class FakePlugin implements Plugin
{
    public function getId(): string
    {
        return 'fake';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([FakePluginPage::class]);
    }

    public function boot(Panel $panel): void {}
}
