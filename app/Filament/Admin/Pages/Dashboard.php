<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Widgets\ExpiringBatchesWidget;
use App\Filament\Admin\Widgets\FinancialSummaryWidget;
use App\Filament\Admin\Widgets\PaymentMethodSummaryWidget;
use App\Filament\Admin\Widgets\ProductMarginWidget;
use App\Filament\Admin\Widgets\RecentOrdersWidget;
use App\Filament\Admin\Widgets\RecentTablesWidget;
use App\Filament\Admin\Widgets\RecentTransactionsWidget;
use App\Filament\Admin\Widgets\TransactionChartWidget;
use App\Filament\Concerns\RequiresPermission;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    use RequiresPermission;

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?string $title = 'Dashboard';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    public function getWidgets(): array
    {
        return [
            // Só aparece em loja de varejo com produto que controla validade (canView).
            ExpiringBatchesWidget::class,
            FinancialSummaryWidget::class,
            PaymentMethodSummaryWidget::class,
            ProductMarginWidget::class,
            TransactionChartWidget::class,
            RecentTransactionsWidget::class,
            RecentOrdersWidget::class,
            RecentTablesWidget::class,
        ];
    }

    public function getColumns(): int|array
    {
        return 2;
    }
}
