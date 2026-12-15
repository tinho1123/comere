<?php

namespace Tests\Unit\Support;

use App\Support\Money;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    /**
     * Casos em que o round() do PHP 8.3 e do 8.4 discordam (x,xx5 que o
     * float guarda como x,xx4999...). O resultado tem que ser o mesmo nas
     * duas versões e no PDV (JavaScript): meio para cima.
     */
    #[Test]
    public function line_total_rounds_half_up_regardless_of_php_version(): void
    {
        $this->assertSame(12.22, Money::lineTotal(34.90, 0.35));
        $this->assertSame(10.47, Money::lineTotal(29.90, 0.35));
        $this->assertSame(7.48, Money::lineTotal(29.90, 0.25));
        $this->assertSame(1.01, Money::lineTotal(1.01, 1));
        $this->assertSame(55.8, Money::lineTotal(27.90, 2));
        $this->assertSame(15.91, Money::lineTotal(29.90, 0.532)); // 15,9068
        $this->assertSame(0.0, Money::lineTotal(0.01, 0.001));
    }
}
