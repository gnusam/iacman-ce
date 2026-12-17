<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Changing one's own password changes the hash the session was opened with, which would
     * sign the editor out on the next request. The session takes the new hash, as Filament documents.
     */
    protected function afterSave(): void
    {
        $user = $this->getRecord();

        if ($user->getKey() === Filament::auth()->id() && request()->hasSession() && $this->data['password'] !== null && $this->data['password'] !== '') {
            request()->session()->put(['password_hash_'.Filament::getAuthGuard() => $user->getAuthPassword()]);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => UserResource::canDelete($this->getRecord())),
        ];
    }
}
