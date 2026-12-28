<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    private const VISITOR = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/ip', fn (Request $request) => $request->ip());
    }

    protected function tearDown(): void
    {
        // Trusted proxies are static on the request class and would leak into other tests
        Request::setTrustedProxies([], -1);

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: ?string, 1: string, 2: string, 3: string}>
     */
    public static function requests(): array
    {
        return [
            'default: public client cannot fake its address' => [null, '203.0.113.9', '6.6.6.6', '203.0.113.9'],
            'default: loopback proxy reports the visitor' => [null, '127.0.0.1', self::VISITOR, self::VISITOR],
            'default: private proxy reports the visitor' => [null, '10.1.2.3', self::VISITOR, self::VISITOR],
            'default: address faked in front of a proxy is ignored' => [null, '10.1.2.3', '6.6.6.6, '.self::VISITOR, self::VISITOR],
            'listed public proxy reports the visitor' => ['203.0.113.0/24, private_ranges', '203.0.113.9', self::VISITOR, self::VISITOR],
            'unlisted private proxy is ignored' => ['203.0.113.0/24', '10.1.2.3', '6.6.6.6', '10.1.2.3'],
            'empty list trusts no proxy' => ['', '127.0.0.1', '6.6.6.6', '127.0.0.1'],
        ];
    }

    public function test_the_environment_sets_the_trusted_proxies(): void
    {
        $this->assertSame('private_ranges', config('trustedproxy.proxies'));

        $_ENV['TRUSTED_PROXIES'] = '203.0.113.0/24';

        try {
            $this->assertSame('203.0.113.0/24', (require config_path('trustedproxy.php'))['proxies']);
        } finally {
            unset($_ENV['TRUSTED_PROXIES']);
        }
    }

    #[DataProvider('requests')]
    public function test_only_trusted_proxies_can_report_the_visitor_address(
        ?string $proxies,
        string $connectingAddress,
        string $forwardedFor,
        string $expected,
    ): void {
        if ($proxies !== null) {
            config(['trustedproxy.proxies' => $proxies]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $connectingAddress])
            ->withHeader('X-Forwarded-For', $forwardedFor)
            ->get('/_test/ip')
            ->assertOk()
            ->assertContent($expected);
    }
}
