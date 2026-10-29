<?php
namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\{AccelerationApp, AccelerationCountry, DedicatedLease, DedicatedProduct, Order};
use App\Services\Acceleration\{DedicatedIpService, ProviderRegistry};
use App\Services\ServerService;
use Illuminate\Http\Request;

class AccelerationController extends Controller
{
    public function market(Request $request)
    {
        $servers = ServerService::getAvailableServers($request->user());
        $names = array_column($servers, 'name');
        $formatted = app(\App\Http\Controllers\V1\Client\ClientController::class)->addPrefixToServerName($servers);
        $displayNames = array_combine($names, array_column($formatted, 'name'));
        $countries = AccelerationCountry::where('enabled', true)->get()->map(fn ($country) => [
            'code' => $country->code, 'name' => $country->name,
            'proxy_names' => array_values(array_map(fn ($name) => $displayNames[$name], array_intersect($country->proxy_names, $names))),
        ]);
        return $this->success(['apps' => AccelerationApp::where('enabled', true)->orderBy('sort')->get(['id', 'name', 'rules', 'countries']),
            'countries' => $countries]);
    }

    public function products(Request $request, ProviderRegistry $registry, DedicatedIpService $service)
    {
        return $this->success(DedicatedProduct::where('enabled', true)->get()->map(function ($product) use ($request, $registry, $service) {
            try { $ready = $registry->get($product->channel)->ready() && $service->canUse($request->user(), $product); } catch (\Throwable) { $ready = false; }
            return ['id' => $product->id, 'name' => $product->name, 'country' => $product->country,
                'city' => $product->city_name, 'price' => $product->price, 'days' => 30, 'available' => $ready];
        }));
    }

    public function purchase(Request $request, DedicatedIpService $service)
    {
        $data = $request->validate(['product_id' => 'required|integer|exists:v2_dedicated_products,id']);
        $order = $service->createOrder($request->user(), DedicatedProduct::findOrFail($data['product_id']));
        return $this->success(['trade_no' => $order->trade_no]);
    }

    public function leases(Request $request)
    {
        $orders = Order::where('user_id', $request->user()->id)->where('product_kind', 'dedicated_ip')->get()->keyBy('id');
        $leases = DedicatedLease::where('user_id', $request->user()->id)->orderByDesc('id')->get()->map(function ($lease) use ($orders) {
            $order = $orders->get($lease->order_id);
            $status = $lease->status;
            if ((int) $order?->status === Order::STATUS_CANCELLED) $status = 'cancelled';
            if ($status === 'active' && $lease->expires_at <= time()) $status = 'expired';
            if ($status === 'acquiring' && $lease->updated_at->timestamp < time() - 90) $status = 'needs_review';
            return ['id' => $lease->id, 'name' => $lease->product_snapshot['name'], 'status' => $status,
                'country' => $lease->product_snapshot['country'], 'transit_country' => $lease->product_snapshot['transit_country'],
                'expires_at' => $lease->expires_at, 'trade_no' => $order?->trade_no,
                'price' => $lease->product_snapshot['price'], 'order_status' => $order?->status,
                'proxy' => $status === 'active' ? $lease->proxy : null];
        });
        return $this->success($leases)->header('Cache-Control', 'no-store');
    }
}
