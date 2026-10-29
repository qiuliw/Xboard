<?php
namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\{AccelerationApp, AccelerationCountry, DedicatedLease, DedicatedProduct};
use App\Services\Acceleration\{DedicatedIpService, ProviderRegistry};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccelerationController extends Controller
{
    public function fetch()
    {
        return $this->success(['apps' => AccelerationApp::all(), 'countries' => AccelerationCountry::all(),
            'products' => DedicatedProduct::all(), 'channels' => array_keys(config('acceleration.channels', [])),
            'leases' => DedicatedLease::orderByDesc('id')->limit(100)->get()]);
    }

    public function saveApp(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer|exists:v2_acceleration_apps,id', 'name' => 'required|string|max:100',
            'enabled' => 'required|boolean', 'sort' => 'integer',
            'countries' => 'required|array|min:1|max:50', 'countries.*' => 'required|regex:/^[A-Z]{2}$/',
            'rules' => 'required|array|min:1|max:500',
            'rules.*.type' => 'required|in:DOMAIN,DOMAIN-SUFFIX,PROCESS-NAME,PROCESS-PATH,IP-CIDR,IP-CIDR6',
            'rules.*.value' => ['required', 'string', 'max:255', 'not_regex:/[,\r\n]/'],
        ]);
        foreach ($data['rules'] as $rule) {
            if (str_starts_with($rule['type'], 'DOMAIN') && !preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z0-9-]+$/', $rule['value'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['rules' => '域名规则格式错误']);
            }
            if (str_starts_with($rule['type'], 'IP-CIDR')) {
                $parts = explode('/', $rule['value']);
                $v6 = $rule['type'] === 'IP-CIDR6';
                if (count($parts) !== 2 || !filter_var($parts[0], FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
                    || !ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > ($v6 ? 128 : 32)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['rules' => 'IP 网段规则格式错误']);
                }
            }
        }
        $id = $data['id'] ?? null; unset($data['id']);
        return $this->success(AccelerationApp::updateOrCreate(['id' => $id], $data));
    }

    public function saveCountry(Request $request)
    {
        $data = $request->validate(['code' => 'required|regex:/^[A-Z]{2}$/', 'name' => 'required|string|max:100',
            'enabled' => 'required|boolean', 'proxy_names' => 'required|array|max:500',
            'proxy_names.*' => 'required|string|max:255|distinct']);
        return $this->success(AccelerationCountry::updateOrCreate(['code' => $data['code']], $data));
    }

    public function saveProduct(Request $request)
    {
        $data = $request->validate(['id' => 'nullable|integer|exists:v2_dedicated_products,id',
            'name' => 'required|string|max:100', 'channel' => ['required', Rule::in(array_keys(config('acceleration.channels', [])))],
            'country' => 'required|regex:/^[A-Z]{2}$/', 'transit_country' => 'required|exists:v2_acceleration_countries,code',
            'city_name' => 'required|string|max:100', 'proxies_type' => 'required|in:Native,Broadcast',
            'purpose_web' => 'required|string|max:100', 'price' => 'required|integer|min:1|max:10000000', 'enabled' => 'required|boolean']);
        $id = $data['id'] ?? null; unset($data['id']);
        return $this->success(DedicatedProduct::updateOrCreate(['id' => $id], $data));
    }

    public function inventory(Request $request, ProviderRegistry $registry)
    {
        $data = $request->validate(['product_id' => 'required|integer|exists:v2_dedicated_products,id']);
        $product = DedicatedProduct::findOrFail($data['product_id']);
        return $this->success($registry->get($product->channel)->inventory($product->toArray()));
    }

    public function reconcile(Request $request, DedicatedIpService $service)
    {
        $data = $request->validate(['lease_id' => 'required|integer|exists:v2_dedicated_leases,id', 'address' => 'required|ip']);
        $service->reconcile(DedicatedLease::findOrFail($data['lease_id']), $data['address']);
        return $this->success(true);
    }
}
