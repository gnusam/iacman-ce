<?php

namespace App\Models;

use App\Support\CostFigures;
use Database\Factories\ProviderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['key', 'kind', 'label', 'account', 'billable', 'enabled', 'config', 'last_collected_at'])]
class Provider extends Model
{
    /** @use HasFactory<ProviderFactory> */
    use HasFactory;

    /** The dashboard figures are kept for a few minutes: a change to a provider drops them. */
    protected static function booted(): void
    {
        static::saved(fn () => CostFigures::forget());
        static::deleted(fn () => CostFigures::forget());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'billable' => 'boolean',
            'enabled' => 'boolean',
            'config' => 'array',
            'last_collected_at' => 'datetime',
        ];
    }

    /** @return HasMany<\App\Models\Resource, $this> */
    public function resources(): HasMany
    {
        return $this->hasMany(Resource::class);
    }
}
