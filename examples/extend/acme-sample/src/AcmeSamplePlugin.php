<?php

namespace Acme\Sample;

use Filament\Contracts\Plugin;
use Filament\Panel;

class AcmeSamplePlugin implements Plugin
{
    public function getId(): string
    {
        return 'acme-sample';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([AcmeSamplePage::class]);
    }

    public function boot(Panel $panel): void {}
}
