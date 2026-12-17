<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Resources\Servers\ServerCost;
use App\Filament\Resources\Servers\ServerResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

class EditServer extends EditRecord
{
    protected static string $resource = ServerResource::class;

    /** The monthly cost sits under the title: it is what one opens a server to know. */
    public function getSubheading(): string|Htmlable|null
    {
        $cost = ServerCost::text($this->record->load('resources'));

        return __('servers.fields.cost').': '.($cost ?? __('servers.cost.none'));
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
