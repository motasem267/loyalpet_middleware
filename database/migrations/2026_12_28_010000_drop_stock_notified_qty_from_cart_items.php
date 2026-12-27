<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // إشعار الكمية بقى بيتبعت مع كل محاولة زيادة فوق المتوفر — ما عادش فيه منع تكرار
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropColumn('stock_notified_qty');
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->decimal('stock_notified_qty', 15, 3)->nullable()->after('price_at_add');
        });
    }
};
