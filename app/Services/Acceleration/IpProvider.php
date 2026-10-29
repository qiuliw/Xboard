<?php

namespace App\Services\Acceleration;

interface IpProvider
{
    public function purchase(array $product): array;
    public function inventory(array $product): array;
    public function details(array $addresses): array;
    public function normalize(array $node, string $country): array;
    public function ready(): bool;
}
