<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Actualizarea 0.1.5: toate produsele PETPRO+ se elibereaza doar pe reteta veterinara,
 * deci ies de la vanzarea online (pe site raman vizibile, cu pret, fara buton de cos).
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('products')
            ->where(fn ($q) => $q->where('name', 'like', '%petpro%')->orWhere('name', 'like', '%pet pro%')->orWhere('name', 'like', '%pet-pro%')->orWhere('slug', 'like', '%petpro%'))
            ->get(['id', 'name'])
            ->filter(fn ($p) => Product::isRxRange((string) $p->name))
            ->pluck('id')->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('products')->whereIn('id', $chunk)
                ->update(['sale_restriction' => 'rx', 'sold_online' => false, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Restrictia se poate schimba din admin, produs cu produs.
    }
};
