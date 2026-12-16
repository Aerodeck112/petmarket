<?php

use App\Enums\StockStatus;
use App\Models\Product;
use App\Services\Import\SupplierBatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La cererea administratorului:
 * - produsele lotului Dona VET devin active pe site si „in stoc” (lotul se importa intai, daca nu a fost importat);
 * - niciun produs nu mai ramane „stoc epuizat”: cele epuizate trec „in stoc”, fara urmarirea cantitatii
 *   (administratorul le sterge manual pe cele care nu mai exista la furnizor).
 */
return new class extends Migration
{
    private const BATCH = 'donavet-2026-12';

    public function up(): void
    {
        $batches = app(SupplierBatch::class);
        if (array_key_exists(self::BATCH, SupplierBatch::available())) {
            try {
                if (! Product::withTrashed()->where('import_batch', self::BATCH)->exists()) {
                    $batches->import(self::BATCH);
                }
                $batches->publish(self::BATCH);
            } catch (Throwable $e) {
                Log::warning('Lotul Dona VET nu a putut fi publicat la actualizare: '.$e->getMessage());
            }
        }

        $restock = fn ($q) => $q->where('stock_status', StockStatus::OutOfStock->value)
            ->update(['stock_status' => StockStatus::InStock->value, 'manage_stock' => false]);
        $restock(DB::table('products')->whereNull('deleted_at'));
        $restock(DB::table('product_variants'));
    }

    public function down(): void {}
};
