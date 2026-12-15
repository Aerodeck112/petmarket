<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - products.import_batch: lotul de import al furnizorului din care provine produsul (ex. donavet-2026-12),
 *   ca lotul sa poata fi verificat, publicat sau anulat impreuna.
 * - categories.listing_priority: in lista „Recomandate” a unei categorii, produsele din subcategoriile cu prioritate
 *   mai mare apar primele. Aparatura pentru clinici veterinare urca astfel pe primele pagini din Echipamente veterinare,
 *   inaintea consumabilelor.
 */
return new class extends Migration
{
    private const APARATURA = [
        'ati-anestezie-si-monitorizare', 'cabinete-clinici-veterinare', 'chirurgie', 'custi-internare-contentie',
        'iluminare-operatorie-si-examinare', 'mobilier-si-inox', 'oxigenoterapie-si-icu', 'stomatologie',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'import_batch')) {
            Schema::table('products', function (Blueprint $t) {
                $t->string('import_batch', 64)->nullable()->index();
            });
        }
        if (! Schema::hasColumn('categories', 'listing_priority')) {
            Schema::table('categories', function (Blueprint $t) {
                $t->unsignedSmallInteger('listing_priority')->default(0);
            });
        }

        DB::table('categories')
            ->whereIn('path', array_map(fn ($s) => 'echipamente-veterinare/'.$s, self::APARATURA))
            ->update(['listing_priority' => 10]);
        cache()->forget('catalog.tree');
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropIndex(['import_batch']);
            $t->dropColumn('import_batch');
        });
        Schema::table('categories', fn (Blueprint $t) => $t->dropColumn('listing_priority'));
    }
};
