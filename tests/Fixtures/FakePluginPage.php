<?php

namespace Tests\Fixtures;

use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

/** The page of the fake integration plugin, at /admin/fake-plugin. */
class FakePluginPage extends Page
{
    protected static ?string $slug = 'fake-plugin';

    protected static bool $shouldRegisterNavigation = false;

    public function content(Schema $schema): Schema
    {
        return $schema->components([Text::make('Fake plugin page')]);
    }
}
