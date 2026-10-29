<?php

namespace Tests\Unit\Services;

use App\Services\Acceleration\WanzihkProvider;
use PHPUnit\Framework\TestCase;

class WanzihkProviderTest extends TestCase
{
    private function node(array $extra = []): array
    {
        return array_merge(['proxy_id' => 123, 'proxy_address' => '203.0.113.10',
            'port' => 8837, 'protocols' => 3, 'proxy_status' => 1,
            'username' => 'owner', 'password' => ' secret ', 'country_code' => 'US',
            'expired_at_unix' => time() + 2592000, 'udp_status' => true, 'order_id' => 'upstream-1'], $extra);
    }

    public function test_unknown_protocol_is_not_guessed(): void
    {
        $provider = new WanzihkProvider(['protocol_map' => []]);
        $this->expectException(\UnexpectedValueException::class);
        $provider->normalize($this->node(), 'US');
    }

    public function test_normalizes_confirmed_protocol_without_trimming_password(): void
    {
        $provider = new WanzihkProvider(['protocol_map' => ['3' => 'socks5']]);
        $result = $provider->normalize($this->node(), 'US');
        $this->assertSame('123', $result['upstream_id']);
        $this->assertSame('socks5', $result['proxy']['type']);
        $this->assertSame(' secret ', $result['proxy']['password']);
    }

    public function test_wrong_country_cannot_be_delivered(): void
    {
        $provider = new WanzihkProvider(['protocol_map' => ['3' => 'socks5']]);
        $this->expectException(\UnexpectedValueException::class);
        $provider->normalize($this->node(), 'JP');
    }

    public function test_expired_proxy_cannot_be_delivered(): void
    {
        $provider = new WanzihkProvider(['protocol_map' => ['3' => 'socks5']]);
        $this->expectException(\UnexpectedValueException::class);
        $provider->normalize($this->node(['expired_at_unix' => time() - 1]), 'US');
    }
}
