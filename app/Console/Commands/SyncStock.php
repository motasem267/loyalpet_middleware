<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\StockService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sync:stock')]
#[Description('سحب كميات المخزن (Bin) من ERPNext وإعادة حساب المتوفر لكل منتج')]
class SyncStock extends Command
{
    public function handle(StockService $stock): int
    {
        $count = $stock->syncAll();

        $this->info("تمت مزامنة {$count} صنف من مخزن ".config('erpnext.warehouse').'.');
        $this->info('منتجات خلصت (المتوفر 0): '.Product::where('available_qty', '<=', 0)->count());

        if (! config('erpnext.stock_check')) {
            $this->warn('فحص المخزون مقفول — فعّله بـ STOCK_CHECK_ENABLED=true في .env ثم php artisan config:cache');
        }

        return self::SUCCESS;
    }
}
