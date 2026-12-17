<?php

namespace App\Filament\Admin\Resources\StoreRoleResource\Pages;

use App\Filament\Admin\Resources\StoreRoleResource;
use App\Models\StoreRole;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateStoreRole extends CreateRecord
{
    protected static string $resource = StoreRoleResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        [$data, $permissions] = StoreRoleResource::collectPermissions($data);
        $data['company_id'] = Filament::getTenant()->id;

        /** @var StoreRole $role */
        $role = parent::handleRecordCreation($data);
        $role->syncPermissions($permissions);

        return $role;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
