<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\CompanyHourResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\CompanyHour;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class CompanyHourResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = CompanyHour::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'Horário de Funcionamento';

    protected static ?string $modelLabel = 'Horário';

    protected static ?string $pluralModelLabel = 'Horário de Funcionamento';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Horário de funcionamento')
                ->schema([
                    Toggle::make('is_closed')
                        ->label('Fechado neste dia')
                        ->reactive()
                        ->columnSpanFull(),

                    TimePicker::make('opens_at')
                        ->label('Abre às')
                        ->seconds(false)
                        ->hidden(fn ($get) => $get('is_closed'))
                        ->required(fn ($get) => ! $get('is_closed')),

                    TimePicker::make('closes_at')
                        ->label('Fecha às')
                        ->seconds(false)
                        ->hidden(fn ($get) => $get('is_closed'))
                        ->required(fn ($get) => ! $get('is_closed')),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('day_of_week')
            ->paginated(false)
            ->columns([
                TextColumn::make('day_of_week')
                    ->label('Dia')
                    ->icon('heroicon-o-calendar-days')
                    ->formatStateUsing(fn ($state) => CompanyHour::DAY_NAMES[$state] ?? $state)
                    ->width('180px'),

                TextColumn::make('is_closed')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Fechado' : 'Aberto')
                    ->color(fn (bool $state): string => $state ? 'danger' : 'success'),

                TextColumn::make('opens_at')
                    ->label('Abre às')
                    ->formatStateUsing(fn ($state) => $state ? substr($state, 0, 5) : '—'),

                TextColumn::make('closes_at')
                    ->label('Fecha às')
                    ->formatStateUsing(fn ($state) => $state ? substr($state, 0, 5) : '—'),
            ])
            ->actions([
                EditAction::make()->label('Editar')->modalHeading(
                    fn (CompanyHour $record) => 'Horário — '.CompanyHour::DAY_NAMES[$record->day_of_week]
                ),
            ])
            ->emptyStateHeading('Nenhum horário configurado')
            ->emptyStateDescription('Defina o horário de funcionamento para cada dia da semana.')
            ->emptyStateIcon('heroicon-o-clock');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCompanyHours::route('/'),
        ];
    }
}
