<?php

namespace Tests\Fixtures;

use App\Models\User;
use Filament\Resources\Resource;

/** Stands for a resource of the kernel. */
class KernelFixtureResource extends Resource
{
    protected static ?string $model = User::class;

    public static function getPages(): array
    {
        return [];
    }
}
