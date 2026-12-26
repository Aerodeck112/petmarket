<?php

namespace App\Console\Commands;

use App\Services\Pricing\SupplierPriceList;
use Illuminate\Console\Command;

/**
 * Actualizarea preturilor dintr-o lista de furnizor (acelasi lucru ca in admin: Catalog → Liste prețuri furnizori).
 *   php artisan petmarket:supplier-prices pamas-2026-12-10                 previzualizare + raport CSV, fara scriere
 *   php artisan petmarket:supplier-prices pamas-2026-12-10 --apply         aplica randurile „Se actualizează”
 *   php artisan petmarket:supplier-prices /cale/lista.xlsx --markup=12     lista noua, adaos 12%
 * Anularea: Catalog → Gestiune prețuri → Istoric → Anulează.
 */
class SupplierPrices extends Command
{
    protected $signature = 'petmarket:supplier-prices {list? : id-ul listei livrate sau calea unui fișier .xlsx/.csv/.json}
        {--markup=15 : adaosul, 0–15%} {--include-over30 : aplică și diferențele de peste 30%} {--include-regulated : aplică și produsele cu regim special} {--fix-vat : la produsele fără cotă proprie setează cota TVA din listă}
        {--report= : fișierul CSV pentru raport} {--apply : aplică actualizarea}';

    protected $description = 'Actualizează prețurile produselor existente dintr-o listă de furnizor (preț de listă + adaos ≤ 15%)';

    public function handle(SupplierPriceList $lists): int
    {
        $source = $this->argument('list');
        if (! $source) {
            $this->table(['Listă', 'Titlu'], collect(SupplierPriceList::available())->map(fn ($t, $k) => [$k, $t])->values()->all());

            return self::SUCCESS;
        }
        $plan = $lists->plan($source, ['markup' => $this->option('markup'), 'include_over30' => $this->option('include-over30'), 'include_regulated' => $this->option('include-regulated'), 'fix_vat' => $this->option('fix-vat')],
            is_file($source) ? basename($source) : null);
        foreach (SupplierPriceList::STATUSES as $key => $label) {
            if ($n = $plan['counts'][$key] ?? 0) {
                $this->line(str_pad((string) $n, 6, ' ', STR_PAD_LEFT).'  '.$label);
            }
        }
        $this->line(str_pad((string) $plan['counts']['total'], 6, ' ', STR_PAD_LEFT).'  rânduri în listă (adaos '.$plan['options']['markup'].'%)');
        if ($report = $this->option('report')) {
            file_put_contents($report, $lists->csv($plan));
            $this->info('Raport: '.$report);
        }
        if ($this->option('apply')) {
            $r = $lists->apply($plan);
            $this->info("Actualizate: {$r['updated']}; sărite (preț schimbat între timp): {$r['skipped']}.".($r['change'] ? " Anulare: Gestiune prețuri → modificarea #{$r['change']->id}." : ''));
        }

        return self::SUCCESS;
    }
}
