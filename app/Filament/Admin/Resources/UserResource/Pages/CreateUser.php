<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use App\Services\StoreAccess;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return $this->createWithAccess($data);
        } catch (ValidationException $e) {
            // As regras de acesso falam dos campos sem o prefixo do formulário.
            throw ValidationException::withMessages(collect($e->errors())
                ->mapWithKeys(fn ($messages, $field) => [str_starts_with($field, 'data.') ? $field : 'data.'.$field => $messages])
                ->all());
        }
    }

    private function createWithAccess(array $data): Model
    {
        $company = filament()->getTenant();

        unset($data['_email_exists']);

        $owner = (bool) ($data['is_owner'] ?? false);
        $roleId = isset($data['store_role_id']) ? (int) $data['store_role_id'] : null;
        unset($data['is_owner'], $data['store_role_id']);
        $access = app(StoreAccess::class);

        // E-mail já cadastrado: só vincula o usuário existente a esta loja se a senha
        // informada corresponder à senha real daquela conta — evita que qualquer admin
        // vincule (e ganhe exposição de dados para) uma conta de terceiro só por saber o e-mail.
        $existing = User::where('email', $data['email'])->first();

        if ($existing) {
            if (! Hash::check($data['password'] ?? '', $existing->password)) {
                throw ValidationException::withMessages([
                    'data.password' => 'Senha incorreta para a conta já cadastrada com este e-mail.',
                ]);
            }

            $access->grant($company, auth()->user(), $existing, $owner, $roleId);

            Notification::make()
                ->title('Usuário vinculado')
                ->body("O usuário {$existing->name} foi vinculado a esta loja.")
                ->success()
                ->send();

            return $existing;
        }

        // Novo e-mail: cria o usuário e vincula à loja atual, com o acesso escolhido.
        return DB::transaction(function () use ($data, $company, $access, $owner, $roleId) {
            /** @var User $user */
            $user = User::create($data);
            $access->grant($company, auth()->user(), $user, $owner, $roleId);

            return $user;
        });
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
