<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Concerns\PersistsUserExtras;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateUser extends CreateRecord
{
    use PersistsUserExtras;

    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $data = $this->splitUserData($data, null);

        return DB::transaction(function () use ($data) {
            $user = User::create($data + ['status' => 'active']);
            $this->persistExtras($user);

            return $user;
        });
    }
}
