<?php

namespace App\Filament\Admin\Resources\StoreRoleResource\Pages;

use App\Filament\Admin\Resources\StoreRoleResource;
use App\Models\StoreRole;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditStoreRole extends EditRecord
{
    protected static string $resource = StoreRoleResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return StoreRoleResource::fillPermissions($data, $this->getRecord()->permissionKeys());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        [$data, $permissions] = StoreRoleResource::collectPermissions($data);

        /** @var StoreRole $record */
        $record->update($data);
        $record->syncPermissions($permissions);

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
