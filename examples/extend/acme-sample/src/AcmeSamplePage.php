<?php

namespace Acme\Sample;

use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

/** The page of the package, at /admin/acme-sample, behind the same login as the rest of the panel. */
class AcmeSamplePage extends Page
{
    protected static ?string $slug = 'acme-sample';

    protected static ?string $navigationLabel = 'Acme sample';

    public function content(Schema $schema): Schema
    {
        return $schema->components([Text::make('This page comes from the acme/iacman-sample package.')]);
    }
}
