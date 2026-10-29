<?php

namespace App\Services\Acceleration;

use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

final class WanzihkProvider implements IpProvider
{
    public function __construct(private array $config) {}

    public function ready(): bool
    {
        return !empty($this->config['user_id']) && !empty($this->config['token'])
            && count(array_intersect($this->config['protocol_map'] ?? [], ['socks5', 'http'])) > 0;
    }

    private function request(string $method, array $payload = []): array
    {
        if (empty($this->config['user_id']) || empty($this->config['token'])) {
            throw new \RuntimeException('渠道尚未配置');
        }
        // Do not retry purchase, or propagate an HTTP exception containing credentials.
        try {
            $response = Http::connectTimeout(5)->timeout(25)->withOptions(['allow_redirects' => false])
                ->post('https://api.wanzihk.com/api/N1/' . $method, [
                    ...$payload, 'UserId' => (string) $this->config['user_id'], 'Token' => $this->config['token'],
                ]);
            $data = $response->json();
            if (!$response->successful() || !is_array($data) || ($data['Code'] ?? null) !== 1000) {
                throw new \RuntimeException();
            }
            return $data;
        } catch (\Throwable) {
            throw new \RuntimeException('上游请求结果需核对');
        }
    }

    public function purchase(array $product): array
    {
        return $this->request('OpenApiPurchase', [
            'proxies_type' => $product['proxies_type'], 'purpose_web' => $product['purpose_web'],
            'udp_status' => true, 'city_name' => $product['city_name'], 'count' => 1,
        ]);
    }

    public function inventory(array $product): array
    {
        return $this->request('OpenApiInventory', [
            'proxies_type' => $product['proxies_type'], 'purpose_web' => $product['purpose_web'],
        ])['Data']['country_list'] ?? [];
    }

    public function details(array $addresses): array
    {
        return $this->request('OpenApiDetail', ['proxy_address' => array_values($addresses)])['Data'] ?? [];
    }

    public function normalize(array $node, string $country): array
    {
        $protocol = ($this->config['protocol_map'] ?? [])[(string) ($node['protocols'] ?? '')] ?? null;
        if (!in_array($protocol, ['socks5', 'http'], true)
            || ($node['country_code'] ?? '') !== $country
            || (int) ($node['proxy_status'] ?? 0) !== 1
            || !empty($node['expired'])
            || (int) ($node['expired_at_unix'] ?? 0) <= time()
            || !filter_var($node['proxy_address'] ?? '', FILTER_VALIDATE_IP)
            || !filter_var($node['port'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            || empty($node['proxy_id']) || empty($node['username']) || !is_string($node['password'] ?? null)
            || $node['password'] === '') {
            throw new UnexpectedValueException('上游 IP 信息或协议未确认，需核对');
        }
        return [
            'upstream_id' => (string) $node['proxy_id'], 'upstream_order_id' => (string) ($node['order_id'] ?? ''),
            'country' => $country, 'expires_at' => (int) $node['expired_at_unix'],
            'proxy' => [
                'type' => $protocol, 'server' => $node['proxy_address'], 'port' => (int) $node['port'],
                'username' => $node['username'], 'password' => $node['password'],
                ...($protocol === 'socks5' ? ['udp' => (bool) ($node['udp_status'] ?? false)] : []),
            ],
        ];
    }
}
