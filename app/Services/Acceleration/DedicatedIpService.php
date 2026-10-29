<?php
namespace App\Services\Acceleration;

use App\Exceptions\ApiException;
use App\Models\{AccelerationCountry, DedicatedLease, DedicatedProduct, Order, User};
use App\Services\{UserService, ServerService};
use App\Services\RealName\RealNameService;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;

final class DedicatedIpService
{
    public function __construct(private ProviderRegistry $providers) {}

    public function canUse(User $user, DedicatedProduct $product): bool
    {
        if (!app(UserService::class)->isAvailable($user) || $user->u + $user->d >= $user->transfer_enable) return false;
        $country = AccelerationCountry::where('code', $product->transit_country)->where('enabled', true)->first();
        return $country && count(array_intersect($country->proxy_names, array_column(ServerService::getAvailableServers($user), 'name'))) > 0;
    }

    public function createOrder(User $user, DedicatedProduct $product): Order
    {
        app(RealNameService::class)->assertVerified($user);
        return DB::transaction(function () use ($user, $product) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            $product = DedicatedProduct::lockForUpdate()->findOrFail($product->id);
            if (!$product->enabled || !$this->providers->get($product->channel)->ready()
                || !$this->canUse($user, $product)) {
                throw new ApiException('产品暂不可用，请确认有效套餐包含中转区域');
            }
            if (app(UserService::class)->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException('请先处理未完成订单');
            }
            $balance = min(max(0, (int) $user->balance), (int) $product->price);
            if ($balance > 0) {
                $user->balance -= $balance;
                $user->save();
            }
            $order = Order::create([
                'user_id' => $user->id, 'plan_id' => null, 'product_kind' => 'dedicated_ip',
                'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
                'trade_no' => Helper::generateOrderNo(), 'total_amount' => $product->price - $balance,
                'balance_amount' => $balance,
                'status' => Order::STATUS_PENDING,
            ]);
            DedicatedLease::create(['order_id' => $order->id, 'user_id' => $user->id,
                'product_id' => $product->id, 'channel' => $product->channel,
                'status' => 'pending', 'product_snapshot' => $product->toArray()]);
            return $order;
        });
    }

    public function fulfill(int $orderId): void
    {
        // Commit the claim before calling a supplier without idempotency support.
        $lease = DB::transaction(function () use ($orderId) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            if ((int) $order->status !== Order::STATUS_PROCESSING || $order->product_kind !== 'dedicated_ip') return null;
            $lease = DedicatedLease::where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            if ($lease->status !== 'pending') return null;
            $lease->update(['status' => 'acquiring']);
            return $lease;
        });
        if (!$lease) return;
        try {
            $provider = $this->providers->get($lease->channel);
            if (!$provider->ready()) throw new \RuntimeException('渠道尚未配置');
            $receipt = $provider->purchase($lease->product_snapshot);
            // Keep the receipt encrypted for reconciliation, including unknown protocol codes.
            $lease->update(['receipt' => $receipt]);
            $nodes = $receipt['NodeInfos'] ?? [];
            if (($receipt['Quantity'] ?? 0) !== 1 || count($nodes) !== 1) {
                throw new \UnexpectedValueException('采购返回数量不符');
            }
            $this->activate($lease, $provider->normalize($nodes[0], $lease->product_snapshot['country']));
        } catch (\Throwable) {
            $lease->update(['status' => 'needs_review', 'error' => '采购结果或代理信息待核对，请联系客服']);
        }
    }

    public function reconcile(DedicatedLease $lease, string $address): void
    {
        if (!in_array($lease->status, ['needs_review', 'acquiring'], true)
            || ($lease->status === 'acquiring' && $lease->updated_at->timestamp > time() - 90)) {
            throw new ApiException('该记录暂不能核对');
        }
        $provider = $this->providers->get($lease->channel);
        $nodes = $provider->details([$address]);
        if (count($nodes) !== 1 || ($nodes[0]['proxy_address'] ?? '') !== $address) {
            throw new ApiException('上游明细与核对地址不符');
        }
        $this->activate($lease, $provider->normalize($nodes[0], $lease->product_snapshot['country']));
    }

    private function activate(DedicatedLease $lease, array $node): void
    {
        DB::transaction(function () use ($lease, $node) {
            $order = Order::lockForUpdate()->findOrFail($lease->order_id);
            $lease = DedicatedLease::lockForUpdate()->findOrFail($lease->id);
            if ($lease->status === 'active') return;
            if ((int) $order->status !== Order::STATUS_PROCESSING) throw new ApiException('订单未支付');
            $lease->update([
                'status' => 'active', 'upstream_id' => $node['upstream_id'],
                'upstream_order_id' => $node['upstream_order_id'], 'proxy' => $node['proxy'],
                'expires_at' => $node['expires_at'], 'error' => null,
            ]);
            $order->update(['status' => Order::STATUS_COMPLETED]);
        });
    }
}
