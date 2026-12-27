<?php

use App\Services\Pricing\SupplierPriceList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * La cererea administratorului: prețurile din lista Pamas (10.12.2026) se aplică automat la actualizare, cu regula
 * „preț de listă cu TVA + 15%”, rotunjit în jos. Se actualizează doar potrivirile exacte (cod + EAN), fără
 * diferențe de peste 30% și fără produse cu regim special; produsele hrană cu cota implicită a magazinului (21%)
 * primesc cota din listă (11%). Prețurile schimbate între timp sunt sărite; reluarea nu mai schimbă nimic.
 * Anulare: Catalog → Gestiune prețuri → Istoric.
 */
return new class extends Migration
{
    public function up(): void
    {
        $service = app(SupplierPriceList::class);
        if (! array_key_exists('pamas-2026-12-10', SupplierPriceList::available())) {
            return;
        }
        try {
            $plan = $service->plan('pamas-2026-12-10', ['markup' => 15, 'fix_vat' => true]);
            $result = $service->apply($plan);
            Log::info('Prețurile Pamas aplicate la actualizare', ['actualizate' => $result['updated'], 'sarite' => $result['skipped']] + $plan['counts']);
        } catch (Throwable $e) {
            Log::warning('Prețurile Pamas nu au putut fi aplicate la actualizare: '.$e->getMessage());
        }
    }

    public function down(): void {}
};
