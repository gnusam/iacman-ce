<?php

namespace App\Models;

use App\Support\CostFigures;
use Database\Factories\ResourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'provider_id', 'hosted_on_server_id', 'external_id', 'type', 'name', 'status', 'region', 'ipv4', 'ipv6',
    'specs', 'monthly_cost', 'currency', 'raw', 'cost_source', 'cost_exemption', 'cost_observed_at',
    'cost_period_end', 'first_seen_at', 'last_seen_at', 'decommissioned_at',
])]
class Resource extends Model
{
    /** @use HasFactory<ResourceFactory> */
    use HasFactory;

    /** The dashboard figures are kept for a few minutes: a change to a resource drops them. */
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
            'specs' => 'array',
            'raw' => 'array',
            'monthly_cost' => 'decimal:2',
            'cost_observed_at' => 'datetime',
            'cost_period_end' => 'date',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'decommissioned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Provider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    /**
     * The logical server this resource is hosted on (hosted_on_server_id), as opposed to the
     * servers() it is a part of.
     *
     * @return BelongsTo<Server, $this>
     */
    public function hostedOnServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'hosted_on_server_id');
    }

    /** @return BelongsToMany<Server, $this> */
    public function servers(): BelongsToMany
    {
        return $this->belongsToMany(Server::class);
    }

    /** @return BelongsToMany<Client, $this> */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class);
    }
}
