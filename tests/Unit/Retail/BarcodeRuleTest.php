<?php

namespace Tests\Unit\Retail;

use App\Rules\Barcode;
use App\Services\Retail\ProductSheetImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class BarcodeRuleTest extends TestCase
{
    private function errorFor(mixed $value): ?string
    {
        $error = null;
        (new Barcode)->validate('barcode', $value, function ($message) use (&$error) {
            $error = $message;
        });

        return $error;
    }

    #[Test]
    public function it_accepts_valid_gtins_and_internal_codes(): void
    {
        foreach (['7891000100103', '5901234123457', '96385074', ' 7891000315507 ', 'PADARIA-01', '123', null, ''] as $code) {
            $this->assertNull($this->errorFor($code), "Deveria aceitar [{$code}]");
        }
    }

    #[Test]
    public function it_rejects_gtin_with_wrong_check_digit(): void
    {
        $this->assertNotNull($this->errorFor('7891000100104'));
        $this->assertNotNull($this->errorFor('96385075'));
    }

    #[Test]
    public function it_rejects_invalid_characters(): void
    {
        $this->assertNotNull($this->errorFor('789 100/0100103'));
        $this->assertNotNull($this->errorFor(str_repeat('A', 33)));
    }

    #[Test]
    #[DataProvider('numbers')]
    public function it_parses_brazilian_and_us_numbers(string $input, ?float $expected): void
    {
        $this->assertSame($expected, ProductSheetImporter::parseNumber($input));
    }

    public static function numbers(): array
    {
        return [
            ['1.234,56', 1234.56],
            ['12,5', 12.5],
            ['12.50', 12.5],
            ['R$ 3,99', 3.99],
            ['40', 40.0],
            ['', null],
            ['abc', null],
        ];
    }
}
