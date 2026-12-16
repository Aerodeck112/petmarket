<?php

namespace App\Console\Commands;

use App\Services\Import\SupplierBatch;
use Illuminate\Console\Command;

/**
 * Importul unui lot de la furnizor (database/seeders/data/batches/{lot}). Fara optiuni: importa ca ciorne.
 *   php artisan petmarket:import-batch donavet-2026-12 --dry-run    verificare, fara scriere
 *   php artisan petmarket:import-batch donavet-2026-12              import / reluare (idempotent)
 *   php artisan petmarket:import-batch donavet-2026-12 --rollback   sterge ciornele lotului
 * Acelasi lucru din admin: Catalog → Loturi furnizori.
 */
class ImportSupplierBatch extends Command
{
    protected $signature = 'petmarket:import-batch {batch? : id-ul lotului} {--dry-run : doar raportul, fara scriere} {--rollback : sterge produsele lotului ramase ciorne} {--publish : dupa import, publica ciornele lotului si le pune in stoc}';

    protected $description = 'Importă (ca ciorne) un lot de produse de la furnizor, cu verificare și anulare';

    public function handle(SupplierBatch $batches): int
    {
        $id = $this->argument('batch');
        if (! $id) {
            $this->table(['Lot', 'Titlu'], collect(SupplierBatch::available())->map(fn ($t, $k) => [$k, $t])->values()->all());

            return self::SUCCESS;
        }

        if ($this->option('rollback')) {
            $r = $batches->rollback($id);
            $this->info("Șterse {$r['deleted']} ciorne din lotul {$id}; rămase (publicate de administrator): {$r['kept']}.");

            return self::SUCCESS;
        }

        $report = $this->option('dry-run') ? $batches->check($id) : $batches->import($id);
        if ($this->option('publish') && ! $this->option('dry-run')) {
            $this->info('Publicate și puse în stoc: '.$batches->publish($id));
        }
        $this->table(['#', 'SKU', 'Produs', 'Preț', 'TVA', 'Rezultat', 'Detalii'], collect($report['rows'])->map(fn ($r) => [
            $r['order'], $r['sku'], mb_strimwidth($r['name'], 0, 60, '…'), $r['price'] !== null ? number_format($r['price'], 2, ',', '.') : '',
            $r['vat'].'%', $r['status'], trim($r['message'].' '.implode(' ', $r['notes'])),
        ])->all());
        $this->line(($this->option('dry-run') ? 'Verificare (nimic scris): ' : 'Import: ').json_encode($report['counts'], JSON_UNESCAPED_UNICODE));

        return empty($report['counts']['eroare']) ? self::SUCCESS : self::FAILURE;
    }
}
