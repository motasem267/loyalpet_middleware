<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Models\Bundle;
use App\Models\BundleItem;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * المخزون: نسخة من Bin (مخزن erpnext.warehouse) في stock_levels، ومنها بيتحسب available_qty
 * لكل منتج:
 * - صنف مخزني: الكمية ناقص المحجوز لطلبات تانية (actual - reserved)
 * - باقة / وزن (Product Bundle): أقل عدد ينفع يتعمل من مكوّناته — نص كيلو من سايب فيه
 *   3 كيلو = 6
 * - قالب أو صنف مش مخزني: null (بلا حد) — القالب بيظهر لو عنده Variant متوفر
 */
class StockService
{
    public function __construct(private ERPNextService $erp) {}

    /**
     * مزامنة كاملة (sync:stock) — بديل أي ويبهوك ضاع.
     */
    public function syncAll(): int
    {
        $bins = $this->erp->getAll('Bin',
            filters: [['warehouse', '=', config('erpnext.warehouse')]],
            fields: ['item_code', 'actual_qty', 'reserved_qty'],
        );

        DB::transaction(function () use ($bins) {
            DB::table('stock_levels')->delete();

            foreach (array_chunk($bins, 500) as $chunk) {
                DB::table('stock_levels')->insert(array_map(fn (array $bin) => [
                    'item_code' => $bin['item_code'],
                    'actual_qty' => (float) ($bin['actual_qty'] ?? 0),
                    'reserved_qty' => (float) ($bin['reserved_qty'] ?? 0),
                    'updated_at' => now(),
                ], $chunk));
            }
        });

        $this->recompute();

        return count($bins);
    }

    /**
     * @param  array<int, array{item_code: string, actual_qty: mixed, reserved_qty: mixed}>  $bins
     */
    public function applyBins(array $bins): void
    {
        foreach ($bins as $bin) {
            DB::table('stock_levels')->updateOrInsert(
                ['item_code' => $bin['item_code']],
                [
                    'actual_qty' => (float) ($bin['actual_qty'] ?? 0),
                    'reserved_qty' => (float) ($bin['reserved_qty'] ?? 0),
                    'updated_at' => now(),
                ],
            );
        }

        $this->recompute(array_column($bins, 'item_code'));
    }

    /**
     * قراءة مباشرة من ERPNext للأصناف دي (ومكوّنات الباقات اللي فيها) قبل تأكيد الطلب —
     * لو ERPNext مش متاح بنكمل بالنسخة المحلية.
     */
    public function refreshLive(array $itemCodes): void
    {
        $codes = array_values(array_unique([
            ...$itemCodes,
            ...BundleItem::whereIn('bundle_id', Bundle::whereIn('item_code', $itemCodes)->select('id'))->pluck('item_code')->all(),
        ]));

        if ($codes === []) {
            return;
        }

        try {
            $bins = collect($this->erp->getAll('Bin',
                filters: [['warehouse', '=', config('erpnext.warehouse')], ['item_code', 'in', $codes]],
                fields: ['item_code', 'actual_qty', 'reserved_qty'],
            ))->keyBy('item_code');
        } catch (\Throwable $e) {
            Log::warning('[Stock] تعذر قراءة المخزون من ERPNext، بنكمل بالنسخة المحلية: '.$e->getMessage());

            return;
        }

        // صنف من غير Bin في المخزن ده = كميته صفر
        $this->applyBins(array_map(
            fn (string $code) => $bins->get($code) ?? ['item_code' => $code, 'actual_qty' => 0, 'reserved_qty' => 0],
            $codes,
        ));
    }

    /**
     * يعيد حساب available_qty — للأصناف دي والباقات اللي هي مكوّن فيها، أو للكل (null).
     */
    public function recompute(?array $itemCodes = null): void
    {
        $products = Product::query()
            ->when($itemCodes !== null, fn ($q) => $q->whereIn('item_code', [
                ...$itemCodes,
                ...Bundle::whereIn('id', BundleItem::whereIn('item_code', $itemCodes)->select('bundle_id'))->pluck('item_code')->all(),
            ]))
            ->withExists('variants')
            ->get(['id', 'erp_name', 'item_code', 'is_stock_item', 'available_qty']);

        if ($products->isEmpty()) {
            return;
        }

        $bundles = Bundle::whereIn('item_code', $products->pluck('item_code'))->with('items')->get()->keyBy('item_code');
        $componentCodes = $bundles->flatMap(fn (Bundle $b) => $b->items->pluck('item_code'));
        $allCodes = $products->pluck('item_code')->merge($componentCodes)->unique()->values();

        $stock = DB::table('stock_levels')->whereIn('item_code', $allCodes)->get()->keyBy('item_code');
        $stockItems = Product::whereIn('item_code', $allCodes)->where('is_stock_item', true)->pluck('item_code')->flip();

        $free = function (string $code) use ($stock, $stockItems): ?float {
            if (! $stockItems->has($code)) {
                return null; // مش مخزني (خدمة مثلًا) = بلا حد
            }

            $row = $stock->get($code);

            return $row ? max(0.0, (float) $row->actual_qty - (float) $row->reserved_qty) : 0.0;
        };

        foreach ($products as $product) {
            $available = match (true) {
                $product->variants_exists => null,
                $bundles->has($product->item_code) => $this->bundleAvailability($bundles->get($product->item_code), $free),
                default => $free($product->item_code),
            };

            if ($available !== $product->available_qty) {
                Product::whereKey($product->id)->update(['available_qty' => $available]);
            }
        }
    }

    private function bundleAvailability(Bundle $bundle, callable $free): ?float
    {
        $limits = $bundle->items
            ->map(function (BundleItem $item) use ($free) {
                $available = $free($item->item_code);

                // floor بهامش صغير: 1.5 ÷ 0.5 ممكن تطلع 2.9999 بسبب الكسور
                return $available === null || (float) $item->qty <= 0
                    ? null
                    : floor($available / (float) $item->qty + 1e-9);
            })
            ->filter(fn ($limit) => $limit !== null);

        return $limits->isEmpty() ? null : (float) $limits->min();
    }

    /**
     * كميات السلة اللي فوق المتوفر بتتقلص للمتوفر، والزبون ياخد إشعار (مرة وحدة لكل كمية).
     *
     * $always: وقت تأكيد الطلب الإشعار بيتبعت دايمًا — الطلب بيتوقف، والإشعار هو الطريقة
     * الوحيدة اللي الزبون يعرف بيها السبب.
     *
     * @return bool فيه كمية اتغيرت
     */
    public function capCart(Cart $cart, bool $always = false): bool
    {
        $changed = false;

        foreach ($cart->items()->with('product')->get() as $item) {
            $limit = $item->product?->stockLimit();

            if ($limit === null || (float) $item->quantity <= $limit) {
                continue;
            }

            $item->update(['quantity' => $limit]);
            $this->notifyLimited($cart->user, $item, $limit, always: $always);
            $changed = true;
        }

        return $changed;
    }

    /**
     * الكمية اتقلصت للمتوفر — إشعار للزبون (التطبيق ما فيهش مكان يعرض رسالة الخطأ).
     * ما يتكررش لنفس المنتج إلا لو المتوفر نفسه اتغير.
     */
    public function notifyLimited(User $user, CartItem $item, float $available, bool $justAdded = false, bool $always = false): void
    {
        if (! $always && $item->stock_notified_qty !== null && (float) $item->stock_notified_qty === $available) {
            return;
        }

        $item->update(['stock_notified_qty' => $available]);

        $name = $item->product?->item_name ?? $item->erp_item_code;
        $qty = static::formatQty($available);

        $body = $justAdded
            ? "المتوفر حاليًا من منتج: {$name} هو {$qty}، تمت إضافتها للسلة، وباقي الكمية ستتوفر قريبًا إن شاء الله."
            : "المتوفر حاليًا من منتج: {$name} هو {$qty}، وتم تعديل الكمية في السلة، وباقي الكمية ستتوفر قريبًا إن شاء الله.";

        SendPushNotification::dispatch('stock_limited', 'الكمية المتوفرة محدودة', $body, [$user->id], $this->productData($item));
    }

    /**
     * @param  string[]  $names  المنتجات اللي اتشالت من السلة (خلصت من المخزن أو اتخفت)
     */
    public function notifyRemoved(User $user, array $names): void
    {
        if ($names === []) {
            return;
        }

        $list = implode('، ', array_map(fn ($name) => "\"{$name}\"", $names));

        SendPushNotification::dispatch(
            'stock_removed',
            'منتج غير متوفر',
            (count($names) > 1 ? "المنتجات {$list} غير متوفرة حاليًا وتم حذفها" : "المنتج {$list} غير متوفر حاليًا وتم حذفه")
                .' من السلة، وسيتوفر قريبًا إن شاء الله.',
            [$user->id],
        );
    }

    public static function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');
    }

    private function productData(CartItem $item): array
    {
        $product = $item->product;

        return $product && Product::openableInApp()->whereKey($product->id)->exists()
            ? ['product_id' => $product->id]
            : [];
    }
}
