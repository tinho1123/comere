<?php

namespace App\Filament\Admin\Resources\ProductResource\Pages;

use App\Filament\Admin\Resources\ProductResource;
use App\Models\ProductsCategories;
use App\Services\Retail\ProductCsvImporter;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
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
                ->modalDescription('Salve a planilha como CSV (Excel: Arquivo › Salvar como › CSV). Produtos com o mesmo código de barras, ou o mesmo nome quando não houver código, são atualizados.')
                ->modalSubmitActionLabel('Importar')
                ->schema([
                    Placeholder::make('template')
                        ->hiddenLabel()
                        ->content(fn () => new HtmlString(
                            '<a href="'.e(route('admin.products.csv-template')).'" class="text-primary-500 underline font-medium">Baixar planilha modelo</a>'
                            .' <span class="text-gray-400">— colunas: nome, codigo_barras, preco_venda, preco_custo, estoque, estoque_minimo, ncm</span>'
                        )),
                    FileUpload::make('file')
                        ->label('Arquivo CSV')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel', '.csv'])
                        ->maxSize(5120)
                        ->storeFiles(false)
                        ->required(),
                    Select::make('category_id')
                        ->label('Categoria para os produtos novos')
                        ->helperText('Dá para mudar a categoria de cada produto depois, na lista.')
                        ->options(fn () => ProductsCategories::orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->required(),
                ])
                ->action(function (array $data): void {
                    /** @var TemporaryUploadedFile $file */
                    $file = $data['file'];

                    $result = app(ProductCsvImporter::class)->import(
                        Filament::getTenant(),
                        $file->getRealPath(),
                        (int) $data['category_id'],
                    );

                    $summary = "{$result['created']} criados, {$result['updated']} atualizados";
                    if ($result['skipped'] > 0) {
                        $summary .= ", {$result['skipped']} ignorados";
                    }

                    $notification = Notification::make()
                        ->title('Importação concluída')
                        ->body($summary.($result['errors'] ? "\n\n".implode("\n", array_slice($result['errors'], 0, 8)) : ''))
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
