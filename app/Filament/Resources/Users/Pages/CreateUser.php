<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /** An account made here has no mail to confirm: the administrator who made it vouches for the address. */
    protected function handleRecordCreation(array $data): Model
    {
        $user = new User($data);
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }
}
