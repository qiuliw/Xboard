<?php

namespace App\Services\Acceleration;

final class ProviderRegistry
{
    public function get(string $channel): IpProvider
    {
        $config = config('acceleration.channels')[$channel] ?? null;
        if (!is_array($config)) {
            throw new \RuntimeException('未知 IP 渠道');
        }
        return match ($config['driver'] ?? '') {
            'wanzihk' => new WanzihkProvider($config),
            default => throw new \RuntimeException('IP 渠道适配器尚未安装'),
        };
    }
}
