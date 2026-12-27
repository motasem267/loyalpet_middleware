<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Services\CouponService;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CartController extends Controller
{
    public function index(Request $request, StockService $stock): JsonResponse
    {
        $cart = Cart::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->first();

        $removed = $cart ? $cart->removeUnavailableItems() : [];

        // الكمية في المخزن ممكن تكون نقصت من وقت الإضافة — السلة بتتعدل والزبون ياخد إشعار
        if ($cart) {
            $stock->notifyRemoved($request->user(), $removed);
            $stock->capCart($cart);
        }

        $cart?->load('items.product');

        return response()->json([
            'data' => $this->transformCart($cart),
            // أسماء المنتجات اللي اتشالت من السلة لأنها اتخفت/اتوقفت — التطبيق ممكن ينبّه الزبون
            'removed_items' => $removed,
        ]);
    }

    public function store(Request $request, StockService $stock): JsonResponse
    {
        $validated = $request->validate([
            'item_code' => ['required', 'string'],
            'quantity' => ['nullable', 'numeric', 'min:0.001'],
        ]);

        $product = Product::visibleInApp()
            ->where('item_code', $validated['item_code'])
            ->first();

        if (! $product) {
            throw ValidationException::withMessages([
                'item_code' => ['المنتج غير موجود أو غير متاح حاليًا'],
            ]);
        }

        // لو المنتج ده "Template" وعنده Variants حقيقية فعلًا (item_code بتوعهم
        // موجودين في products)، مينفعش يتضاف للسلة بـ item_code بتاعه هو نفسه —
        // لازم يتحدد Variant بعينه (حجم/نكهة) الأول من GET /products/{id}.
        if ($product->variants()->exists()) {
            throw ValidationException::withMessages([
                'item_code' => ['لازم تختار الحجم/النكهة الأول قبل الإضافة للسلة'],
            ]);
        }

        $cart = Cart::firstOrCreate([
            'user_id' => $request->user()->id,
            'status' => 'active',
        ]);

        $item = $cart->items()->where('erp_item_code', $validated['item_code'])->first();
        $quantity = (float) ($item?->quantity ?? 0) + ($validated['quantity'] ?? 1);

        // أكتر من المتوفر: المنتج بينضاف بالكمية المتوفرة بس، والزبون ياخد إشعار بيها
        $limit = $product->stockLimit();
        $capped = $limit !== null && $quantity > $limit;
        $quantity = $capped ? $limit : $quantity;

        if ($item) {
            // بنحدّث السعر لآخر سعر معروف للمنتج كل مرة — مش بس نزوّد الكمية،
            // وإلا الكمية الجديدة تتحسب بسعر قديم مجمّد من أول إضافة.
            $item->update([
                'quantity' => $quantity,
                'price_at_add' => $product->price,
            ]);
        } else {
            $item = $cart->items()->create([
                'erp_item_code' => $validated['item_code'],
                'quantity' => $quantity,
                'price_at_add' => $product->price,
            ]);
        }

        if ($capped) {
            $stock->notifyLimited($request->user(), $item->setRelation('product', $product), $limit, justAdded: true);
        }

        // الكوبونات ما تنطبقش مع الباقات — إضافة باقة لسلة فيها كوبون بتشيله، والتطبيق بينبّه الزبون
        $couponRemoved = null;

        if ($cart->coupon_code && CouponService::hasPackage([$product->item_code])) {
            $cart->removeCoupon();
            $couponRemoved = CouponService::REMOVED_FOR_PACKAGE;
        }

        $cart->load('items.product');

        return response()->json(['data' => $this->transformCart($cart, $couponRemoved)], 201);
    }

    public function update(Request $request, string $itemCode, StockService $stock): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'min:0.001'],
        ]);

        $cartItem = $this->findCartItem($request, $itemCode);
        $limit = $cartItem->product?->stockLimit();
        $capped = $limit !== null && (float) $validated['quantity'] > $limit;

        $cartItem->update(['quantity' => $capped ? $limit : $validated['quantity']]);

        if ($capped) {
            $stock->notifyLimited($request->user(), $cartItem, $limit);
        }

        $cart = $cartItem->cart->load('items.product');

        return response()->json(['data' => $this->transformCart($cart)]);
    }

    public function destroy(Request $request, string $itemCode): JsonResponse
    {
        $cartItem = $this->findCartItem($request, $itemCode);

        $cart = $cartItem->cart;
        $cartItem->delete();

        $cart->load('items.product');

        return response()->json(['data' => $this->transformCart($cart)]);
    }

    /**
     * تطبيق كوبون على السلة — التحقق من ERPNext (صلاحية، عدد الاستعمال، الزبون...)،
     * والخصم بعدها بيتحسب محليًا مع كل عرض للسلة. التحقق النهائي بيتعاد وقت الطلب.
     */
    public function applyCoupon(Request $request, CouponService $coupons): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
        ], [
            'code.required' => 'اكتب كود الكوبون',
        ]);

        $cart = Cart::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->with('items')
            ->first();

        if (! $cart || $cart->items->isEmpty()) {
            throw ValidationException::withMessages([
                'code' => ['السلة فارغة — أضف منتجات أولًا'],
            ]);
        }

        $items = $cart->items->map(fn (CartItem $item) => [
            'item_code' => $item->erp_item_code,
            'qty' => $item->quantity,
            'rate' => $item->price_at_add,
        ])->all();

        $coupon = $coupons->validate($request->user(), trim($validated['code']), $items);

        if (! $coupon) {
            throw ValidationException::withMessages([
                'code' => ['تعذر التحقق من الكوبون حاليًا، حاول مرة أخرى'],
            ]);
        }

        $cart->update(['coupon_code' => $coupon['code'], 'coupon' => $coupon]);

        return response()->json(['data' => $this->transformCart($cart->load('items.product'))]);
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = Cart::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->first();

        $cart?->removeCoupon();

        return response()->json(['data' => $this->transformCart($cart?->load('items.product'))]);
    }

    /**
     * كل مستخدم عنده سلة نشطة واحدة بس، وitem_code فريد جواها (بيتزود في الكمية
     * بدل ما يتكرر السطر وقت الإضافة) — فالتوجيه بـ item_code آمن ومحصور بسلة
     * المستخدم الحالي تلقائيًا، بدون احتياج لفحص ملكية منفصل.
     */
    private function findCartItem(Request $request, string $itemCode): CartItem
    {
        $cart = Cart::where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->first();

        abort_if(! $cart, 404, 'السلة غير موجودة');

        $cartItem = $cart->items()->where('erp_item_code', $itemCode)->first();

        abort_if(! $cartItem, 404, 'المنتج غير موجود في السلة');

        return $cartItem;
    }

    /**
     * total = بعد خصم الكوبون ومن غير التوصيل. coupon_allowed هو اللي بيقرر يظهر حقل
     * الكوبون في التطبيق ولا لا — التطبيق ما بيحددش بنفسه شن هي الباقة.
     */
    private function transformCart(?Cart $cart, ?string $couponRemoved = null): array
    {
        $items = collect($cart?->items ?? [])->map(fn (CartItem $item) => [
            'id' => $item->id,
            'item_code' => $item->erp_item_code,
            'item_name' => $this->itemName($item),
            'image_url' => $item->product?->image_url,
            'quantity' => $item->quantity,
            'price_at_add' => $item->price_at_add,
            'line_total' => $item->line_total,
        ]);

        $subtotal = round($items->sum(fn ($i) => (float) $i['line_total']), 2);
        $coupon = $cart?->coupon_code ? $cart->coupon : null;
        $discount = CouponService::discount($coupon, $subtotal);
        $allowed = ! CouponService::hasPackage($items->pluck('item_code')->all());

        return [
            'items' => $items->values(),
            'subtotal' => $this->money($subtotal),
            'discount' => $this->money($discount),
            'total' => $this->money($subtotal - $discount),
            'coupon' => $coupon ? [
                'code' => $coupon['code'],
                'title' => $coupon['title'] ?? null,
                'discount_type' => $coupon['discount_type'],
                'discount_value' => $coupon['discount_value'],
            ] : null,
            'coupon_allowed' => $allowed,
            'coupon_blocked_reason' => $allowed ? null : CouponService::BLOCKED_REASON,
            'coupon_removed_message' => $couponRemoved,
        ];
    }

    /**
     * التطبيق ما فيهش مكان يعرض رسالة — فلما الكمية توصل للمتوفر، المتبقي بيتكتب في الاسم
     * نفسه داخل السلة: "رويال كانين (المتوفر 3 فقط)".
     */
    private function itemName(CartItem $item): ?string
    {
        $name = $item->product?->item_name;
        $limit = $item->product?->stockLimit();

        return $name !== null && $limit !== null && (float) $item->quantity >= $limit
            ? $name.' (المتوفر '.StockService::formatQty($limit).' فقط)'
            : $name;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
