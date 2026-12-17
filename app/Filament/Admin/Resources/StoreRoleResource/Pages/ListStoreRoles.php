<?php

namespace App\Filament\Admin\Resources\StoreRoleResource\Pages;

use App\Filament\Admin\Resources\StoreRoleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStoreRoles extends ListRecords
{
    protected static string $resource = StoreRoleResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Novo perfil')];
    }
}
