<?php

namespace Tests\Feature\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_proxy-probe', fn (Request $request) => [
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
            'ip' => $request->ip(),
            'url' => url('/x'),
        ]);
    }

    #[Test]
    public function https_from_the_cdn_is_recognized(): void
    {
        $this->get('/_proxy-probe', ['X-Forwarded-Proto' => 'https'])
            ->assertJsonPath('secure', true)
            ->assertJsonPath('url', 'https://'.parse_url(config('app.url'), PHP_URL_HOST).'/x');
    }

    #[Test]
    public function forged_host_and_ip_headers_are_ignored(): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->get('/_proxy-probe', [
                'X-Forwarded-Host' => 'evil.example',
                'X-Forwarded-Port' => '8443',
                'X-Forwarded-For' => '1.2.3.4',
            ]);

        $this->assertNotSame('evil.example', $response->json('host'));
        $this->assertStringNotContainsString('evil.example', $response->json('url'));
        $this->assertStringNotContainsString('8443', $response->json('url'));
        $this->assertSame('203.0.113.7', $response->json('ip'));
    }
}
