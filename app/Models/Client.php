<?php

namespace App\Models;

use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

#[Fillable([
    'source', 'external_id', 'name', 'active', 'email', 'phone', 'address', 'zip', 'city',
    'registration_number', 'last_synced_at',
])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    /** `source` of a client typed in the interface. Reserved: no ClientSource may use it. */
    public const MANUAL = 'manual';

    /**
     * A client typed by hand has no identifier on the other side: external_id is NOT NULL, so
     * one is generated here, never asked for nor shown.
     */
    protected static function booted(): void
    {
        static::creating(function (Client $client): void {
            $client->source ??= self::MANUAL;

            if ($client->source === self::MANUAL && blank($client->external_id)) {
                $client->external_id = (string) Str::ulid();
            }
        });
    }

    /** Typed in the interface, as opposed to synchronised from a ClientSource. */
    public function isManual(): bool
    {
        return $this->source === self::MANUAL;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<\App\Models\Resource, $this> */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class);
    }
}
