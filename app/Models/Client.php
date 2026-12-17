<?php

namespace App\Models;

use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'source', 'external_id', 'name', 'active', 'email', 'phone', 'address', 'zip', 'city',
    'registration_number', 'last_synced_at',
])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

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
