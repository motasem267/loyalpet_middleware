<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Bundle;
use App\Models\CartItem;
use App\Models\PendingSync;
use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['erpnext.url' => 'https://erp.test', 'erpnext.stock_check' => true, 'erpnext.warehouse' => 'Stores - LP']);
        Bus::fake();

        $this->user = User::factory()->create(['erp_customer_id' => 'CUST-1']);
        Sanctum::actingAs($this->user);

        // صنف عادي، سايب بالكيلو + وزن نص كيلو منه (Product Bundle مخفي)، قالب بفارينت، خدمة
        Product::create(['erp_name' => 'FOOD', 'item_code' => 'FOOD', 'item_name' => 'أكل', 'price' => 100, 'is_stock_item' => true]);
        Product::create(['erp_name' => 'STK', 'item_code' => 'STK', 'item_name' => 'سايب', 'price' => 0, 'is_stock_item' => true, 'show_in_app' => false]);
        Product::create(['erp_name' => 'TPL', 'item_code' => 'TPL', 'item_name' => 'قالب', 'price' => 0]);
        Product::create(['erp_name' => 'HALF', 'item_code' => 'HALF', 'item_name' => 'نص كيلو', 'price' => 20, 'variant_of' => 'TPL']);
        Product::create(['erp_name' => 'SRV', 'item_code' => 'SRV', 'item_name' => 'خدمة', 'price' => 5]);

        $bundle = Bundle::create(['erp_name' => 'HALF', 'item_code' => 'HALF', 'title' => 'نص كيلو', 'show_in_app' => false]);
        $bundle->items()->create(['item_code' => 'STK', 'qty' => 0.5]);

        app(StockService::class)->applyBins([
            ['item_code' => 'FOOD', 'actual_qty' => 5, 'reserved_qty' => 2],
            ['item_code' => 'STK', 'actual_qty' => 1.3, 'reserved_qty' => 0],
        ]);
    }

    public function test_availability_is_computed_per_kind(): void
    {
        $this->assertSame(3.0, Product::where('item_code', 'FOOD')->value('available_qty'));
        $this->assertSame(2.0, Product::where('item_code', 'HALF')->value('available_qty')); // 1.3 كيلو ÷ 0.5
        $this->assertNull(Product::where('item_code', 'TPL')->value('available_qty'));
        $this->assertNull(Product::where('item_code', 'SRV')->value('available_qty'));
    }

    public function test_out_of_stock_is_hidden_and_template_follows_variants(): void
    {
        app(StockService::class)->applyBins([['item_code' => 'STK', 'actual_qty' => 0.4, 'reserved_qty' => 0]]);

        $this->assertSame(0.0, Product::where('item_code', 'HALF')->value('available_qty'));
        $this->assertFalse(Product::listable()->where('item_code', 'TPL')->exists());
        $this->postJson('/api/v1/cart/items', ['item_code' => 'HALF'])->assertStatus(422);

        config(['erpnext.stock_check' => false]);
        $this->assertTrue(Product::listable()->where('item_code', 'TPL')->exists());
    }

    public function test_every_attempt_above_stock_caps_and_notifies(): void
    {
        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD', 'quantity' => 5])
            ->assertCreated()
            ->assertJsonPath('data.items.0.quantity', '3.000')
            ->assertJsonPath('data.items.0.item_name', 'أكل (المتوفر 3 فقط)');

        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD'])->assertJsonPath('data.items.0.quantity', '3.000');
        $this->patchJson('/api/v1/cart/items/FOOD', ['quantity' => 9])->assertJsonPath('data.items.0.quantity', '3.000');

        Bus::assertDispatchedAfterResponse(SendPushNotification::class, 3);
        Bus::assertDispatchedAfterResponse(SendPushNotification::class, fn ($job) => $job->type === 'stock_limited'
            && str_contains($job->body, 'المتوفر حاليًا من منتج: أكل هو 3، تمت إضافتها للسلة') && $job->userIds === [$this->user->id]);
    }

    public function test_name_is_plain_below_the_limit(): void
    {
        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD', 'quantity' => 2])
            ->assertJsonPath('data.items.0.item_name', 'أكل');

        Bus::assertNothingDispatched();
    }

    public function test_cart_shrinks_when_stock_drops(): void
    {
        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD', 'quantity' => 3]);
        app(StockService::class)->applyBins([['item_code' => 'FOOD', 'actual_qty' => 1, 'reserved_qty' => 0]]);

        $this->getJson('/api/v1/cart')
            ->assertJsonPath('data.items.0.quantity', '1.000')
            ->assertJsonPath('data.items.0.item_name', 'أكل (المتوفر 1 فقط)');

        Bus::assertDispatchedAfterResponse(SendPushNotification::class, fn ($job) => $job->type === 'stock_limited');
    }

    public function test_order_checks_live_stock_and_stops(): void
    {
        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD', 'quantity' => 3]);
        $this->postJson('/api/v1/cart/items', ['item_code' => 'HALF', 'quantity' => 1]);

        // ERPNext: الأكل نقص لـ 2، والسايب خلص (ما عندوش Bin)
        Http::fake(['erp.test/api/resource/Bin*' => Http::response(['data' => [
            ['item_code' => 'FOOD', 'actual_qty' => 2, 'reserved_qty' => 0],
        ]])]);

        $this->postJson('/api/v1/orders', $this->orderBody())->assertStatus(422);

        $this->assertSame(0, PendingSync::count());
        $this->assertEquals(2, CartItem::where('erp_item_code', 'FOOD')->value('quantity'));
        $this->assertFalse(CartItem::where('erp_item_code', 'HALF')->exists());
        Bus::assertDispatchedAfterResponse(SendPushNotification::class, fn ($job) => $job->type === 'stock_removed' && str_contains($job->body, 'نص كيلو'));

        // التأكيد التاني بالكمية المعدلة يمشي
        $this->postJson('/api/v1/orders', $this->orderBody())->assertStatus(202);
        $this->assertEquals(2, PendingSync::first()->payload['items'][0]['qty']);
    }

    public function test_order_confirm_notifies_when_stock_dropped_again(): void
    {
        // إشعار أول على 3، المخزون زاد والزبون زوّد لـ 6، ورجع 3 قبل التأكيد
        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD', 'quantity' => 5]);
        app(StockService::class)->applyBins([['item_code' => 'FOOD', 'actual_qty' => 6, 'reserved_qty' => 0]]);
        $this->patchJson('/api/v1/cart/items/FOOD', ['quantity' => 6])->assertJsonPath('data.items.0.quantity', '6.000');

        Http::fake(['erp.test/api/resource/Bin*' => Http::response(['data' => [
            ['item_code' => 'FOOD', 'actual_qty' => 3, 'reserved_qty' => 0],
        ]])]);

        $this->postJson('/api/v1/orders', $this->orderBody())->assertStatus(422);

        $this->assertEquals(3, CartItem::where('erp_item_code', 'FOOD')->value('quantity'));
        Bus::assertDispatchedAfterResponse(SendPushNotification::class, 2);
        Bus::assertDispatchedAfterResponse(SendPushNotification::class, fn ($job) => str_contains($job->body, 'أكل هو 3، وتم تعديل الكمية في السلة'));
    }

    public function test_order_uses_local_stock_when_erpnext_is_down(): void
    {
        $this->postJson('/api/v1/cart/items', ['item_code' => 'FOOD', 'quantity' => 2]);
        Http::fake(['*' => Http::response('', 502)]);

        $this->postJson('/api/v1/orders', $this->orderBody())->assertStatus(202);
    }

    public function test_stock_webhook_updates_only_the_online_warehouse(): void
    {
        $secret = 'test-secret';
        config(['erpnext.webhook_secret' => $secret]);

        foreach (['Other WH' => 3.0, 'Stores - LP' => 0.0] as $warehouse => $expected) {
            $body = json_encode(['doctype' => 'Bin', 'items' => [
                ['item_code' => 'FOOD', 'warehouse' => $warehouse, 'actual_qty' => 0, 'reserved_qty' => 0],
            ]]);

            $this->call('POST', '/api/v1/webhooks/erp', [], [], [], [
                'HTTP_X-Frappe-Webhook-Signature' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
                'CONTENT_TYPE' => 'application/json',
            ], $body)->assertOk();

            $this->assertSame($expected, Product::where('item_code', 'FOOD')->value('available_qty'), $warehouse);
        }
    }

    private function orderBody(): array
    {
        return [
            'payment_method' => array_key_first(config('payment.methods')),
            'recipient_name' => 'زبونة',
            'recipient_phone' => '0910000000',
            'delivery_address' => 'طرابلس',
            'delivery_date' => now()->toDateString(),
        ];
    }
}
