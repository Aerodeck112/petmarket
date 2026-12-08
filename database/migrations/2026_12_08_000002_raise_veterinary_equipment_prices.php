<?php

use App\Models\Category;
use App\Services\Pricing\BulkPricing;
use Illuminate\Database\Migrations\Migration;

/**
 * Actualizarea 0.1.6: prețurile din „Echipamente veterinare” (toate subcategoriile) cresc cu 10%, o singură dată,
 * inclusiv prețurile reduse existente. Modificarea apare în Catalog → Gestiune prețuri și se poate anula de acolo.
 */
return new class extends Migration
{
    public function up(): void
    {
        $category = Category::query()->where('path', 'echipamente-veterinare')->first();
        if (! $category) {
            return;
        }
        app(BulkPricing::class)->apply(
            ['categories' => [$category->id], 'brands' => [], 'only_published' => false, 'action' => 'percent', 'direction' => 'up',
                'value' => 10, 'rounding' => 'none', 'include_sale' => true],
            'Echipamente veterinare (toate subcategoriile): +10% (actualizarea 0.1.6)',
        );
    }

    public function down(): void
    {
        // Se anulează din Catalog → Gestiune prețuri.
    }
};
