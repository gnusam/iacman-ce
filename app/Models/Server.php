<?php

namespace App\Models;

use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'hostname', 'os', 'reverse_dns', 'service_type', 'ports_services', 'lifecycle', 'decommission_at', 'notes'])]
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decommission_at' => 'date',
        ];
    }

    /** @return BelongsToMany<\App\Models\Resource, $this> */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(Resource::class);
    }

    /** @return HasMany<\App\Models\Resource, $this> */
    public function hostedResources(): HasMany
    {
        return $this->hasMany(Resource::class, 'hosted_on_server_id');
    }
}
