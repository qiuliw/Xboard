<?php
namespace Tests\Feature;

use App\Models\{AccelerationApp, AccelerationCountry, DedicatedLease, DedicatedProduct, Order, User};
use App\Services\Acceleration\DedicatedIpService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccelerationTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create(['email' => uniqid().'@example.test', 'password' => 'unused',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => bin2hex(random_bytes(16)),
            'plan_id' => 99, 'group_id' => 7, 'transfer_enable' => 12345, 'expired_at' => time() + 86400]);
    }

    private function product(): DedicatedProduct
    {
        config()->set('acceleration.channels.test', ['driver' => 'wanzihk', 'user_id' => 'test-id',
            'token' => 'test-token', 'protocol_map' => ['3' => 'socks5']]);
        AccelerationCountry::create(['code' => 'HK', 'name' => '香港', 'proxy_names' => ['entry'], 'enabled' => true]);
        \App\Models\Server::create(['name' => 'entry', 'type' => 'trojan', 'host' => 'entry.example.test',
            'port' => '443', 'server_port' => 443, 'group_ids' => ['7'], 'show' => true, 'rate' => 1]);
        return DedicatedProduct::create(['name' => '美国独享', 'channel' => 'test', 'country' => 'US',
            'transit_country' => 'HK', 'city_name' => 'Los Angeles', 'proxies_type' => 'Native',
            'purpose_web' => 'test', 'price' => 2000, 'enabled' => true]);
    }

    public function test_market_only_exposes_enabled_applications(): void
    {
        Sanctum::actingAs($this->user());
        AccelerationApp::create(['name' => 'Claude', 'rules' => [['type' => 'DOMAIN-SUFFIX', 'value' => 'claude.ai']],
            'countries' => ['US'], 'enabled' => true]);
        AccelerationApp::create(['name' => 'Hidden', 'rules' => [], 'countries' => [], 'enabled' => false]);
        $this->getJson('/api/v1/user/acceleration/market')->assertOk()
            ->assertJsonCount(1, 'data.apps')->assertJsonPath('data.apps.0.name', 'Claude');
    }

    public function test_paid_addon_does_not_change_plan_and_only_purchases_once(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.wanzihk.com/*' => Http::response(['Code' => 1000, 'Quantity' => 1, 'NodeInfos' => [[
            'proxy_id' => 123, 'proxy_address' => '203.0.113.10', 'port' => 8837, 'protocols' => 3,
            'proxy_status' => 1, 'username' => 'u', 'password' => 'p', 'country_code' => 'US',
            'expired_at_unix' => time() + 2592000, 'udp_status' => true, 'order_id' => 'a',
        ]]])]);
        $user = $this->user();
        $order = app(DedicatedIpService::class)->createOrder($user, $this->product());
        $this->assertTrue((new OrderService($order))->paid('callback'));
        $this->assertTrue((new OrderService($order))->paid('callback'));
        $user->refresh();
        $this->assertEquals(99, $user->plan_id);
        $this->assertEquals(12345, $user->transfer_enable);
        $this->assertSame('active', DedicatedLease::first()->status);
        $this->assertEquals(Order::STATUS_COMPLETED, $order->fresh()->status);
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('"password"', DedicatedLease::first()->getRawOriginal('proxy'));
    }

    public function test_unknown_result_is_held_without_second_purchase(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.wanzihk.com/*' => Http::response('gateway timeout', 504)]);
        $order = app(DedicatedIpService::class)->createOrder($this->user(), $this->product());
        (new OrderService($order))->paid('callback');
        app(DedicatedIpService::class)->fulfill($order->id);
        $this->assertSame('needs_review', DedicatedLease::first()->status);
        $this->assertEquals(Order::STATUS_PROCESSING, $order->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_other_users_cannot_read_lease_credentials(): void
    {
        $owner = $this->user();
        app(DedicatedIpService::class)->createOrder($owner, $this->product());
        Sanctum::actingAs($this->user());
        $this->getJson('/api/v1/user/acceleration/leases')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_addon_does_not_become_plan_upgrade_credit(): void
    {
        $user = $this->user();
        $addon = app(DedicatedIpService::class)->createOrder($user, $this->product());
        $addon->update(['status' => Order::STATUS_COMPLETED]);
        $upgrade = new Order();
        $method = new \ReflectionMethod(OrderService::class, 'getSurplusValue');
        $method->setAccessible(true);
        $method->invoke(new OrderService($upgrade), $user, $upgrade);
        $this->assertEquals(0, $upgrade->surplus_amount);
        $this->assertSame([], $upgrade->surplus_order_ids);
    }

    public function test_ineligible_user_cannot_order_an_unusable_addon(): void
    {
        $user = $this->user();
        $user->update(['group_id' => 8]);
        $product = $this->product();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/acceleration/products')->assertOk()->assertJsonPath('data.0.available', false);
        $this->postJson('/api/v1/user/acceleration/purchase', ['product_id' => $product->id])->assertStatus(400);
        $this->assertDatabaseCount('v2_dedicated_leases', 0);
    }

    public function test_market_names_follow_subscription_protocol_prefixes(): void
    {
        $this->product();
        admin_setting(['show_protocol_to_server_enable' => true]);
        Sanctum::actingAs($this->user());
        $this->getJson('/api/v1/user/acceleration/market')->assertOk()
            ->assertJsonPath('data.countries.0.proxy_names.0', '[trojan]entry');
    }

    public function test_addon_balance_is_reserved_and_cancellation_refunds_once(): void
    {
        $user = $this->user();
        $user->update(['balance' => 1000]);
        $order = app(DedicatedIpService::class)->createOrder($user, $this->product());
        $this->assertEquals(1000, $order->total_amount);
        $this->assertEquals(1000, $order->balance_amount);
        $this->assertEquals(0, $user->fresh()->balance);
        $service = new OrderService($order);
        $this->assertTrue($service->cancel());
        $this->assertFalse($service->cancel());
        $this->assertEquals(1000, $user->fresh()->balance);
    }

    public function test_market_and_admin_management_require_authorization(): void
    {
        $this->getJson('/api/v1/user/acceleration/market')->assertStatus(403);
        Sanctum::actingAs($this->user());
        $path = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $this->getJson('/api/v2/'.$path.'/acceleration/fetch')->assertStatus(403);
    }
}
