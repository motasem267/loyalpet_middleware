<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // نسخة من Bin في ERPNext لمخزن الأونلاين (erpnext.warehouse) — الصنف اللي ما عندوش
        // سطر هنا كميته صفر
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->string('item_code', 100)->unique();
            $table->decimal('actual_qty', 15, 3)->default(0);
            $table->decimal('reserved_qty', 15, 3)->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_stock_item')->default(false)->after('is_active');
            // المتوفر للبيع من التطبيق (محسوب في StockService) — null = بلا حد (قالب، خدمة،
            // أو لسه ما اتحسبش)
            $table->decimal('available_qty', 15, 3)->nullable()->index()->after('is_stock_item');
        });

        Schema::table('cart_items', function (Blueprint $table) {
            // آخر كمية متوفرة اتبعت عنها إشعار للزبون — عشان ما يتكررش نفس الإشعار
            $table->decimal('stock_notified_qty', 15, 3)->nullable()->after('price_at_add');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_levels');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['is_stock_item', 'available_qty']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropColumn('stock_notified_qty');
        });
    }
};
