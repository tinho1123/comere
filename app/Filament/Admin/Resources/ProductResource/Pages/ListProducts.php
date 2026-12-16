<?php

namespace App\Filament\Admin\Resources\ProductResource\Pages;

use App\Filament\Admin\Resources\ProductResource;
use App\Models\ProductsCategories;
use App\Services\Retail\ProductSheetImporter;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected static ?string $title = 'Produtos';

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('import_csv')
                ->label('Importar planilha')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('Importar produtos de uma planilha')
                ->modalDescription('Envie a planilha do Excel (.xlsx) ou um CSV. Produtos com o mesmo código de barras, ou o mesmo nome quando não houver código, são atualizados. Célula vazia não apaga o que já está cadastrado.')
                ->modalSubmitActionLabel('Importar')
                ->schema([
                    Placeholder::make('template')
                        ->hiddenLabel()
                        ->content(fn () => new HtmlString(
                            '<a href="'.e(route('admin.products.import-template')).'" class="text-primary-500 underline font-medium">Baixar planilha modelo (.xlsx)</a>'
                            .'<br><span class="text-gray-400">Só "nome" e "preco_venda" são obrigatórios. As outras colunas: '
                            .e(implode(', ', array_slice(ProductSheetImporter::TEMPLATE_HEADERS, 2))).'.</span>'
                        )),
                    FileUpload::make('file')
                        ->label('Planilha (.xlsx ou .csv)')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'text/csv', 'text/plain', 'application/vnd.ms-excel', '.csv', '.xlsx',
                        ])
                        ->maxSize(5120)
                        ->storeFiles(false)
                        ->required(),
                    Select::make('category_id')
                        ->label('Categoria para os produtos novos')
                        ->helperText('Usada quando a linha não tem a coluna "categoria", ou ela não existe. Dá para mudar depois.')
                        ->options(fn () => ProductsCategories::orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->required(),
                    Toggle::make('dry_run')
                        ->label('Só conferir, sem gravar')
                        ->helperText('Mostra quantos seriam criados e atualizados e os erros de cada linha. Nada muda no cadastro.')
                        ->default(false),
                ])
                ->action(function (array $data): void {
                    /** @var TemporaryUploadedFile $file */
                    $file = $data['file'];

                    $result = app(ProductSheetImporter::class)->import(
                        Filament::getTenant(),
                        $file->getRealPath(),
                        (int) $data['category_id'],
                        (bool) ($data['dry_run'] ?? false),
                    );

                    $dry = $result['dry_run'];
                    $summary = $dry
                        ? "Seriam {$result['created']} criados e {$result['updated']} atualizados"
                        : "{$result['created']} criados, {$result['updated']} atualizados";
                    if ($result['skipped'] > 0) {
                        $summary .= ", {$result['skipped']} com erro (".($dry ? 'seriam ignorados' : 'ignorados').')';
                    }

                    $lines = array_merge($result['errors'], $result['notes']);
                    $shown = array_slice($lines, 0, 10);
                    if (count($lines) > count($shown)) {
                        $shown[] = 'e mais '.(count($lines) - count($shown)).'…';
                    }

                    $notification = Notification::make()
                        ->title($dry ? 'Conferência: nada foi gravado' : 'Importação concluída')
                        ->body($summary.'.'.($shown ? "\n\n".implode("\n", $shown) : ''))
                        ->persistent();

                    ($result['errors'] ? $notification->warning() : $notification->success())->send();
                }),
            Actions\Action::make('export_menu')
                ->label('Exportar Cardápio')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn () => route('admin.products.menu', Filament::getTenant()->uuid))
                ->openUrlInNewTab(),
            Actions\CreateAction::make()
                ->extraAttributes(['data-tour' => 'produto-criar']),
        ];
    }
}
