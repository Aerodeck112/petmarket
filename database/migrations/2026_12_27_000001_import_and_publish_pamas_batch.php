<?php

use App\Models\Product;
use App\Services\Import\SupplierBatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * La cererea administratorului: produsele din oferta Pamas Trading (10.12.2026) care lipseau de pe site se importa
 * si se publica direct, „in stoc”. Pretul = pretul de lista cu TVA × 1,15, rotunjit in jos.
 * Produsele care exista deja pe site (acelasi SKU, EAN, adresa sau nume) nu sunt atinse si nu se dubleaza.
 * Anulare: Catalog → Loturi furnizori → pamas-2026-12 (produsele se trec intai inapoi pe ciorna) sau stergere din Produse.
 */
return new class extends Migration
{
    private const BATCH = 'pamas-2026-12';

    public function up(): void
    {
        if (! array_key_exists(self::BATCH, SupplierBatch::available())) {
            return;
        }
        try {
            $batches = app(SupplierBatch::class);
            if (! Product::withTrashed()->where('import_batch', self::BATCH)->exists()) {
                $result = $batches->import(self::BATCH);
                Log::info('Lotul Pamas importat la actualizare', $result['counts']);
            }
            $batches->publish(self::BATCH);
        } catch (Throwable $e) {
            Log::warning('Lotul Pamas nu a putut fi importat la actualizare: '.$e->getMessage());
        }
    }

    public function down(): void {}
};
