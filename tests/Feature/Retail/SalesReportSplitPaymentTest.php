<?php

namespace Tests\Feature\Retail;

use App\Models\Company;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\SalesReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SalesReportSplitPaymentTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_split_sale_is_counted_in_each_payment_method(): void
    {
        $company = Company::factory()->create();
        $order = Order::create([
            'uuid' => (string) str()->uuid(),
            'company_id' => $company->id,
            'status' => Order::STATUS_DELIVERED,
            'channel' => Order::CHANNEL_PRESENTIAL,
            'payment_method' => Order::PAYMENT_CASH,
            'subtotal' => 67.06,
            'discount_amount' => 0,
            'fee_amount' => 0,
            'total_amount' => 67.06,
            'delivered_at' => now(),
        ]);
        OrderPayment::create(['company_id' => $company->id, 'order_id' => $order->id, 'method' => 'cash', 'amount' => 47.06]);
        OrderPayment::create(['company_id' => $company->id, 'order_id' => $order->id, 'method' => 'pix', 'amount' => 20]);

        $report = app(SalesReportService::class)->report($company, 'month', (int) now()->format('n'), (int) now()->format('Y'));

        $this->assertEqualsWithDelta(47.06, $report['totals']['cash'], 0.001);
        $this->assertEqualsWithDelta(20.0, $report['totals']['pix'], 0.001);
        $this->assertEqualsWithDelta(67.06, $report['grandTotal'], 0.001);
    }
}
