<?php

namespace App\Filament\Resources\Resources\Pages;

use App\Filament\Resources\Resources\ResourceResource;
use Filament\Resources\Pages\EditRecord;

class EditResource extends EditRecord
{
    protected static string $resource = ResourceResource::class;

    /**
     * A cost someone types is a manual one, and the next collection leaves it alone. Only when
     * the amount or the currency actually changed: editing the exemption alone must not turn a
     * cost the provider reported into a manual one. Clearing the amount releases the source, so
     * the provider may state a price again.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $amount = filled($data['monthly_cost'] ?? null) ? round((float) $data['monthly_cost'], 2) : null;
        $before = $this->record->monthly_cost !== null ? round((float) $this->record->monthly_cost, 2) : null;

        $data['monthly_cost'] = $amount;

        if ($amount === $before && $data['currency'] === $this->record->currency) {
            return $data;
        }

        if ($amount === null) {
            $data['cost_source'] = null;
            $data['cost_observed_at'] = null;
        } else {
            $data['cost_source'] = 'manual';
            $data['cost_observed_at'] = now();
        }

        return $data;
    }
}
