<?php

namespace App\Services\Pricing;

use App\Models\Category;
use App\Models\PriceChange;
use App\Models\PriceChangeItem;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Actualizarea preturilor din lista unui furnizor (ex. Pamas Trading): pret de lista cu TVA × (1 + adaos), adaos de
 * cel mult 15%, rotunjit in jos la ban. Se schimba DOAR pretul normal al produselor existente; descrierile, pozele,
 * SKU/EAN, categoriile, stocul, starea si promotiile raman neatinse.
 *
 * Potrivirea este exacta: codul furnizorului = SKU-ul produsului SI codul EAN = EAN-ul produsului, acelasi produs.
 * Orice ambiguitate (o singura cheie, coduri care arata produse diferite, dubluri, TVA diferit, produs cu regim
 * special, diferenta de peste 30%) ramane la verificare si nu se aplica automat.
 *
 * Fluxul: plan() → previzualizare (fara scriere) → apply() pe planul aprobat, conditionat de pretul vechi
 * (daca pretul s-a schimbat intre timp, produsul este sarit). Aplicarea apare in Catalog → Gestiune preturi si se
 * poate anula de acolo. Reluarea aceleiasi liste nu mai schimba nimic (pretul nou = pretul curent).
 */
class SupplierPriceList
{
    public const MAX_MARKUP = 15;

    public const STATUSES = [
        'actualizare' => 'Se actualizează',
        'neschimbat' => 'Preț deja corect',
        'peste30' => 'Diferență peste 30% (de aprobat)',
        'regim' => 'Regim special (rețetă, uz veterinar, antiparazitare, biocide)',
        'tva' => 'TVA diferit pe site',
        'o_cheie' => 'Potrivire doar după cod sau doar după EAN',
        'conflict' => 'Codul și EAN-ul arată produse diferite / dubluri pe site',
        'dublura_lista' => 'Mai multe rânduri din listă pentru același produs',
        'promotie' => 'Produs cu reducere mai mare decât noul preț',
        'fara_pret' => 'Produs fără preț pe site',
        'variabil' => 'Produs cu variante',
        'blocat_lista' => 'Blocat în listă (EAN invalid, regim, conflict în feed)',
        'negasit' => 'Nu există pe site',
    ];

    /** Categoriile ale caror preturi nu se schimba automat (regimul se confirma manual). */
    private const REGULATED_PATHS = ['farmacie-veterinara', 'antiparazitare'];

    public static function root(): string
    {
        return database_path('seeders/data/supplier-prices');
    }

    /** Listele livrate in pachetul de actualizare. @return array<string,string> id => titlu */
    public static function available(): array
    {
        $out = [];
        foreach (glob(self::root().'/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            $meta = self::metaFor($file);
            $out[$id] = $meta['title'] ?? $id;
        }
        krsort($out);

        return $out;
    }

    private static function metaFor(string $file): array
    {
        $meta = preg_replace('/\.json$/', '.meta.json', $file);

        return is_file($meta) ? (json_decode((string) file_get_contents($meta), true) ?: []) : [];
    }

    /**
     * Randurile unei liste. $source = id-ul unei liste livrate sau calea unui fisier incarcat (.json, .csv, .xlsx).
     *
     * @return array{title:string,supplier:string,rows:list<array>}
     */
    public function load(string $source, ?string $originalName = null): array
    {
        if (preg_match('/^[a-z0-9][a-z0-9.-]{0,80}$/', $source) && is_file($file = self::root()."/{$source}.json")) {
            $meta = self::metaFor($file);

            return ['title' => $meta['title'] ?? $source, 'supplier' => $meta['supplier'] ?? 'PAMAS TRADING', 'rows' => $this->fromRecords(json_decode((string) file_get_contents($file), true) ?: [])];
        }
        if (! is_file($source)) {
            throw new RuntimeException('Lista nu a fost găsită.');
        }
        $ext = strtolower(pathinfo($originalName ?: $source, PATHINFO_EXTENSION));
        $records = match ($ext) {
            'json' => json_decode((string) file_get_contents($source), true),
            'csv', 'txt' => $this->readCsv($source),
            'xlsx' => $this->readXlsx($source),
            default => throw new RuntimeException('Format neacceptat. Încarcă lista în format .xlsx, .csv sau .json.'),
        };
        if (! is_array($records) || $records === []) {
            throw new RuntimeException('Fișierul nu conține rânduri.');
        }
        $rows = isset($records[0]) && is_array($records[0]) && array_key_exists('supplier_sku', $records[0])
            ? $this->fromRecords($records)
            : $this->fromSheet($records);
        if ($rows === []) {
            throw new RuntimeException('Nu am găsit coloanele de cod, EAN și preț cu TVA. Verifică dacă primul rând de antet conține „Cod”, „EAN” și „Preț … cu TVA”.');
        }

        return ['title' => $originalName ?: basename($source), 'supplier' => 'PAMAS TRADING', 'rows' => $rows];
    }

    /** Formatul pregatit (01_preturi_*.json / .csv): coduri, EAN, pret de lista cu TVA, TVA, blocaje. */
    private function fromRecords(array $records): array
    {
        $rows = [];
        foreach ($records as $r) {
            if (! is_array($r)) {
                continue;
            }
            $gross = self::money($r['list_price_gross_ron'] ?? null);
            $reasons = is_array($r['hold_reasons'] ?? null) ? $r['hold_reasons'] : array_filter(explode('|', (string) ($r['hold_reasons'] ?? '')));
            $notes = is_array($r['notes'] ?? null) ? $r['notes'] : array_filter(explode('|', (string) ($r['notes'] ?? '')));
            $rows[] = $this->row((string) ($r['supplier_sku'] ?? ''), (string) ($r['ean'] ?? ''), (string) ($r['product_name'] ?? ''),
                (string) ($r['packaging_source'] ?? ''), (string) ($r['section'] ?? ''), $gross, isset($r['vat_pct_inferred']) && $r['vat_pct_inferred'] !== '' ? (int) $r['vat_pct_inferred'] : null,
                array_map('trim', $reasons), array_map('trim', $notes), (int) ($r['source_row'] ?? 0), strtoupper((string) ($r['status'] ?? 'CANDIDATE')) !== 'CANDIDATE');
        }

        return $this->markDuplicates($rows);
    }

    /**
     * Lista bruta a furnizorului (foaia Excel / CSV): antetul se cauta in primele randuri. Coloane recunoscute:
     * cod, EAN, denumire, ambalaj, pret fara TVA, pret cu TVA (nu „pret pe piata”). Randurile fara cod si pret sunt
     * titluri de sectiune.
     *
     * @param  list<list<string>>  $sheet
     */
    private function fromSheet(array $sheet): array
    {
        $map = null;
        $start = 0;
        foreach (array_slice($sheet, 0, 40) as $i => $cells) {
            $found = $this->headerMap(array_map(fn ($c) => (string) $c, (array) $cells));
            if ($found) {
                [$map, $start] = [$found, $i + 1];
                break;
            }
        }
        if (! $map) {
            return [];
        }
        $rows = [];
        $section = '';
        foreach (array_slice($sheet, $start, null, true) as $i => $cells) {
            $cells = array_values(array_map(fn ($c) => trim((string) $c), (array) $cells));
            $code = $cells[$map['code']] ?? '';
            $gross = self::money($cells[$map['gross']] ?? null);
            if ($code === '' || $gross === null) {
                $text = trim(implode(' ', array_filter($cells)));
                if ($text !== '' && $gross === null && $code === '') {
                    $section = Str::limit($text, 120, '');
                }

                continue;
            }
            $net = isset($map['net']) ? self::money($cells[$map['net']] ?? null) : null;
            $vat = null;
            if ($net) {
                $ratio = (int) round(($gross / $net - 1) * 100);
                $vat = in_array($ratio, [11, 21], true) ? $ratio : null;
            }
            $ean = $cells[$map['ean']] ?? '';
            $rows[] = $this->row($code, $ean, $cells[$map['name']] ?? '', isset($map['pack']) ? ($cells[$map['pack']] ?? '') : '', $section,
                $gross, $vat, self::gtin($ean) ? [] : ['EAN_INVALID_OR_MISSING'], [], $i + 1, ! self::gtin($ean));
        }

        return $this->markDuplicates($rows);
    }

    /** @param list<string> $cells @return array<string,int>|null */
    private function headerMap(array $cells): ?array
    {
        $map = [];
        foreach ($cells as $i => $cell) {
            $h = mb_strtolower(Str::ascii(trim($cell)));
            if ($h === '') {
                continue;
            }
            if (! isset($map['ean']) && preg_match('/\b(ean|gtin)\b|cod\s*de?\s*bare|barcode/', $h)) {
                $map['ean'] = $i;
            } elseif (! isset($map['code']) && preg_match('/^(cod|cod produs|cod articol|cod intern|sku|cod pamas)\b/', $h) && ! str_contains($h, 'ean')) {
                $map['code'] = $i;
            } elseif (! isset($map['gross']) && preg_match('/(cu|incl\w*)\s*tva|tva\s*incl/', $h) && ! preg_match('/piata|pia\b|recomandat|raft/', $h)) {
                $map['gross'] = $i;
            } elseif (! isset($map['net']) && preg_match('/(fara|fără)\s*tva/', $h)) {
                $map['net'] = $i;
            } elseif (! isset($map['name']) && preg_match('/denumire|produs|articol|descriere/', $h)) {
                $map['name'] = $i;
            } elseif (! isset($map['pack']) && preg_match('/ambalaj|prezentare|gramaj|cantitate|\bum\b/', $h)) {
                $map['pack'] = $i;
            }
        }

        return isset($map['code'], $map['ean'], $map['gross']) ? $map + ['name' => $map['code']] : null;
    }

    private function row(string $sku, string $ean, string $name, string $pack, string $section, ?float $gross, ?int $vat, array $reasons, array $notes, int $line, bool $held): array
    {
        $sku = strtoupper(trim($sku));
        $grossBani = $gross !== null ? (int) round($gross * 100) : null; // pretul de lista cu TVA, rotunjit la ban (HALF_UP)
        if (! $grossBani || $grossBani <= 0) {
            $reasons[] = 'PRET_LISTA_LIPSA';
            $held = true;
        }

        return [
            'sku' => $sku, 'ean' => trim($ean), 'gtin' => self::gtin($ean), 'name' => trim($name), 'pack' => trim($pack), 'section' => trim($section),
            'list_gross' => $grossBani, 'vat' => $vat, 'reasons' => array_values(array_unique(array_filter($reasons))), 'notes' => array_values(array_filter($notes)),
            'line' => $line, 'held' => $held || $sku === '',
        ];
    }

    private function markDuplicates(array $rows): array
    {
        $counts = array_count_values(array_filter(array_column($rows, 'sku')));
        foreach ($rows as &$r) {
            if (($counts[$r['sku']] ?? 0) > 1) {
                $r['held'] = true;
                $r['reasons'][] = 'COD_REPETAT_IN_LISTA';
            }
        }

        return $rows;
    }

    /**
     * Planul de actualizare (fara nicio scriere). Optiuni: markup (0–15), include_over30, include_regulated,
     * fix_vat (la produsele fara cota proprie, care primesc cota implicita a magazinului, seteaza cota din lista).
     *
     * @return array{token:string,list:array,options:array,rows:list<array>,counts:array<string,int>,created_at:string}
     */
    public function plan(string $source, array $options = [], ?string $originalName = null): array
    {
        $list = $this->load($source, $originalName);
        $markup = max(0, min(self::MAX_MARKUP, (int) ($options['markup'] ?? self::MAX_MARKUP)));
        $options = ['markup' => $markup, 'include_over30' => ! empty($options['include_over30']), 'include_regulated' => ! empty($options['include_regulated']), 'fix_vat' => ! empty($options['fix_vat'])];

        $products = Product::query()->get(['id', 'type', 'name', 'sku', 'gtin', 'status', 'regular_price', 'sale_price', 'sale_starts_at', 'sale_ends_at', 'vat_rate', 'sale_restriction', 'sold_online'])->keyBy('id');
        $bySku = [];
        $byGtin = [];
        foreach ($products as $p) {
            if (($sku = strtoupper(trim((string) $p->sku))) !== '') {
                $bySku[$sku][] = $p->id;
            }
            if ($g = self::gtin((string) $p->gtin)) {
                $byGtin[$g][] = $p->id;
            }
        }
        $regulated = $this->regulatedProductIds();

        $rows = [];
        foreach ($list['rows'] as $r) {
            $new = $r['list_gross'] ? intdiv($r['list_gross'] * (100 + $markup), 100) : null; // rotunjire in jos la ban
            $row = [
                'line' => $r['line'], 'sku' => $r['sku'], 'ean' => $r['ean'], 'name' => $r['name'], 'pack' => $r['pack'],
                'list_gross' => $r['list_gross'], 'vat' => $r['vat'], 'new' => $new, 'product_id' => null, 'site_name' => null,
                'old' => null, 'change_pct' => null, 'status' => null, 'reason' => '', 'notes' => $r['notes'],
            ];
            $s = $bySku[$r['sku']] ?? [];
            $e = $r['gtin'] ? ($byGtin[$r['gtin']] ?? []) : [];
            $id = $s[0] ?? $e[0] ?? null;
            if ($id) {
                $p = $products[$id];
                $row = array_merge($row, ['product_id' => $p->id, 'site_name' => $p->name, 'old' => $p->regular_price !== null ? (int) $p->regular_price : null]);
                if ($row['old'] && $new) {
                    $row['change_pct'] = round(($new / $row['old'] - 1) * 100, 2);
                }
            }

            [$row['status'], $row['reason']] = match (true) {
                $r['held'] => ['blocat_lista', implode(', ', $r['reasons'])],
                ! $s && ! $e => ['negasit', ''],
                count($s) > 1 || count($e) > 1 => ['conflict', 'Mai multe produse pe site cu același cod sau EAN.'],
                $s && $e && $s[0] !== $e[0] => ['conflict', 'Codul arată produsul #'.$s[0].', EAN-ul produsul #'.$e[0].'.'],
                ! $s || ! $e => ['o_cheie', $s ? 'Codul se potrivește, EAN-ul de pe site lipsește sau diferă.' : 'EAN-ul se potrivește, codul de pe site diferă.'],
                default => $this->decide($products[$id], $row, $regulated, $options),
            };
            $row['set_vat'] = $row['status'] === 'actualizare' && $id && $products[$id]->vat_rate === null && $row['vat'] !== null
                && (int) round($products[$id]->vatRate()) !== $row['vat'] ? $row['vat'] : null;
            $rows[] = $row;
        }

        // Acelasi produs vizat de mai multe randuri: niciunul nu se aplica.
        $hits = array_count_values(array_filter(array_map(fn ($r) => in_array($r['status'], ['actualizare', 'neschimbat', 'peste30', 'tva', 'regim', 'promotie'], true) ? $r['product_id'] : null, $rows)));
        foreach ($rows as &$row) {
            if ($row['product_id'] && ($hits[$row['product_id']] ?? 0) > 1 && $row['status'] !== 'blocat_lista') {
                [$row['status'], $row['reason']] = ['dublura_lista', 'Mai multe rânduri din listă duc la produsul #'.$row['product_id'].'.'];
            }
        }
        unset($row);

        $plan = [
            'token' => (string) Str::uuid(), 'list' => ['title' => $list['title'], 'supplier' => $list['supplier'], 'source' => $originalName ? 'upload' : $source],
            'options' => $options, 'rows' => $rows, 'counts' => ['total' => count($rows)] + array_count_values(array_column($rows, 'status')), 'created_at' => now()->toIso8601String(),
        ];
        Cache::put('supplier-prices.plan.'.$plan['token'], $plan, now()->addHours(6));

        return $plan;
    }

    /** @return array{0:string,1:string} */
    private function decide(Product $p, array $row, array $regulated, array $options): array
    {
        $old = $row['old'];
        $new = $row['new'];
        if ($p->type !== 'simple') {
            return ['variabil', 'Prețurile sunt pe variante; se actualizează manual.'];
        }
        if (! $old) {
            return ['fara_pret', ''];
        }
        if (! $options['include_regulated'] && ($p->sale_restriction || ! $p->sold_online || isset($regulated[$p->id]))) {
            return ['regim', $p->sale_restriction ? 'Restricție pe site: '.$p->sale_restriction.'.' : (! $p->sold_online ? 'Nu se vinde online.' : 'Categorie farmacie / antiparazitare.')];
        }
        $setVat = false;
        if ($row['vat'] !== null && (int) round($p->vatRate()) !== $row['vat']) {
            if ($p->vat_rate !== null || ! $options['fix_vat']) {
                return ['tva', 'Pe site '.rtrim(rtrim(number_format($p->vatRate(), 2, '.', ''), '0'), '.').'%'.($p->vat_rate === null ? ' (implicit)' : '').', în listă '.$row['vat'].'%.'];
            }
            $setVat = true; // cota implicita a magazinului (21%) se inlocuieste cu cota din lista, la cererea administratorului
        }
        $vatNote = $setVat ? 'TVA '.$row['vat'].'% (din listă) în loc de cota implicită.' : '';
        if ($new === $old) {
            return $setVat ? ['actualizare', $vatNote] : ['neschimbat', ''];
        }
        if ($p->sale_price !== null && $p->saleIsActive() && (int) $p->sale_price >= $new) {
            return ['promotie', 'Prețul redus actual ('.number_format($p->sale_price / 100, 2, ',', '.').' lei) ar fi mai mare decât noul preț.'];
        }
        if (abs($new / $old - 1) > 0.30 && ! $options['include_over30']) {
            return ['peste30', 'Verifică unitatea de vânzare (bucată / bax) înainte de aprobare.'];
        }

        return ['actualizare', trim($vatNote.' '.($p->sale_price !== null && $p->saleIsActive() ? 'Are reducere activă: se schimbă doar prețul normal.' : ''))];
    }

    /** @return array<int,true> */
    private function regulatedProductIds(): array
    {
        $ids = Category::query()->where(function ($q) {
            foreach (self::REGULATED_PATHS as $path) {
                $q->orWhere('path', $path)->orWhere('path', 'like', $path.'/%')->orWhere('path', 'like', '%/'.$path)->orWhere('path', 'like', '%/'.$path.'/%');
            }
        })->pluck('id');

        return array_fill_keys(DB::table('category_product')->whereIn('category_id', $ids)->distinct()->pluck('product_id')->map(fn ($v) => (int) $v)->all(), true);
    }

    public function cached(string $token): ?array
    {
        return Cache::get('supplier-prices.plan.'.$token);
    }

    /**
     * Aplica planul aprobat: doar randurile „actualizare”, si doar daca pretul de pe site este inca cel din
     * previzualizare. @return array{change:?PriceChange,updated:int,skipped:int}
     */
    public function apply(array $plan, ?int $userId = null): array
    {
        @set_time_limit(300);

        return DB::transaction(function () use ($plan, $userId) {
            $rows = array_values(array_filter($plan['rows'], fn ($r) => $r['status'] === 'actualizare'));
            $change = PriceChange::query()->create([
                'user_id' => $userId,
                'description' => Str::limit('Listă '.$plan['list']['supplier'].' „'.$plan['list']['title'].'”: preț de listă +'.$plan['options']['markup'].'%', 250, '…'),
                'params' => ['source' => 'supplier_list', 'list' => $plan['list'], 'options' => $plan['options'], 'token' => $plan['token']],
                'products_count' => 0,
            ]);
            $updated = 0;
            $skipped = 0;
            foreach ($rows as $r) {
                $product = Product::query()->whereKey($r['product_id'])->where('regular_price', $r['old'])->first();
                if (! $product || $product->type !== 'simple') {
                    $skipped++;

                    continue;
                }
                PriceChangeItem::query()->create([
                    'price_change_id' => $change->id, 'product_id' => $product->id, 'product_variant_id' => null,
                    'old_regular' => $product->regular_price, 'old_sale' => $product->sale_price,
                    'old_sale_starts_at' => $product->sale_starts_at, 'old_sale_ends_at' => $product->sale_ends_at,
                    'new_regular' => $r['new'], 'new_sale' => $product->sale_price,
                    'new_sale_starts_at' => $product->sale_starts_at, 'new_sale_ends_at' => $product->sale_ends_at,
                    'old_vat_rate' => $product->vat_rate, 'new_vat_rate' => ! empty($r['set_vat']) ? $r['set_vat'] : $product->vat_rate,
                ]);
                $product->regular_price = $r['new'];
                if (! empty($r['set_vat'])) {
                    $product->vat_rate = $r['set_vat'];
                }
                $product->save();
                $updated++;
            }
            if ($updated === 0) {
                $change->delete();
                $change = null;
            } else {
                $change->update(['products_count' => $updated]);
            }
            Cache::forget('supplier-prices.plan.'.$plan['token']);

            return ['change' => $change, 'updated' => $updated, 'skipped' => $skipped];
        });
    }

    /** Raportul complet, CSV (separator „;”, pentru Excel). */
    public function csv(array $plan): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Rând listă', 'Cod', 'EAN', 'Denumire în listă', 'Ambalaj', 'Preț listă cu TVA', 'TVA listă', 'Preț nou', 'ID produs', 'Produs pe site', 'Preț actual', 'Diferență %', 'Rezultat', 'Detalii'], ';');
        foreach ($plan['rows'] as $r) {
            fputcsv($out, [
                $r['line'], $r['sku'], $r['ean'] !== '' ? "\u{200B}".$r['ean'] : '', $r['name'], $r['pack'], self::lei($r['list_gross']), $r['vat'], self::lei($r['new']),
                $r['product_id'], $r['site_name'], self::lei($r['old']), $r['change_pct'] !== null ? str_replace('.', ',', (string) $r['change_pct']) : '',
                self::STATUSES[$r['status']] ?? $r['status'], trim($r['reason'].' '.implode(' ', $r['notes'])),
            ], ';');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    public static function lei(?int $bani): string
    {
        return $bani === null ? '' : number_format($bani / 100, 2, ',', '');
    }

    /** Codul EAN/GTIN valid (8, 12, 13 sau 14 cifre, cifra de control corecta), adus la 14 cifre; altfel null. */
    public static function gtin(?string $value): ?string
    {
        $s = preg_replace('/\s+/', '', (string) $value);
        if (! preg_match('/^\d{8}$|^\d{12,14}$/', $s)) {
            return null;
        }
        $sum = 0;
        foreach (array_reverse(str_split($s)) as $i => $d) {
            $sum += (int) $d * ($i % 2 ? 3 : 1);
        }

        return $sum % 10 === 0 ? str_pad($s, 14, '0', STR_PAD_LEFT) : null;
    }

    /** „1.234,56”, „1234.56”, „290,931 lei” → float; altfel null. */
    public static function money(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? (float) $value : null;
        }
        $s = preg_replace('/[^\d,.\-]/', '', (string) $value);
        if ($s === '' || $s === '-') {
            return null;
        }
        if (str_contains($s, ',') && str_contains($s, '.')) {
            $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
        } elseif (str_contains($s, ',')) {
            $s = str_replace(',', '.', $s);
        }

        return is_numeric($s) && (float) $s > 0 ? (float) $s : null;
    }

    /** @return list<array> */
    private function readCsv(string $file): array
    {
        $text = (string) file_get_contents($file);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $first = strtok($text, "\n");
        $sep = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : ',';
        $h = fopen('php://temp', 'w+');
        fwrite($h, $text);
        rewind($h);
        $rows = [];
        while (($cells = fgetcsv($h, null, $sep)) !== false) {
            $rows[] = $cells;
        }
        fclose($h);
        // CSV-ul pregatit (cu antet supplier_sku, ...) devine lista de inregistrari.
        if ($rows && in_array('supplier_sku', $rows[0], true)) {
            $head = $rows[0];

            return array_map(fn ($r) => array_combine($head, array_pad(array_slice($r, 0, count($head)), count($head), '')), array_slice($rows, 1));
        }

        return $rows;
    }

    /** Prima foaie dintr-un .xlsx, ca matrice de texte (fara biblioteci in plus). @return list<list<string>> */
    private function readXlsx(string $file): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Fișierul Excel nu poate fi deschis.');
        }
        try {
            $strings = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                $doc = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_COMPACT);
                foreach ($doc->si ?? [] as $si) {
                    $strings[] = isset($si->t) ? (string) $si->t : implode('', array_map(fn ($r) => (string) $r->t, iterator_to_array($si->r, false)));
                }
            }
            $sheetPath = 'xl/worksheets/sheet1.xml';
            if (($wb = $zip->getFromName('xl/workbook.xml')) !== false && ($rels = $zip->getFromName('xl/_rels/workbook.xml.rels')) !== false) {
                $wbDoc = simplexml_load_string($wb, options: LIBXML_NONET);
                $first = $wbDoc->sheets->sheet[0] ?? null;
                $rid = $first ? (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : '';
                foreach (simplexml_load_string($rels, options: LIBXML_NONET)->Relationship ?? [] as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = ltrim((string) $rel['Target'], '/');
                        $sheetPath = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                    }
                }
            }
            $xml = $zip->getFromName($sheetPath);
            if ($xml === false || strlen($xml) > 80_000_000) {
                throw new RuntimeException('Foaia de calcul lipsește sau este prea mare.');
            }
            $doc = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
            $out = [];
            foreach ($doc->sheetData->row ?? [] as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $col = 0;
                    foreach (str_split(preg_replace('/\d+/', '', (string) $c['r'])) as $ch) {
                        $col = $col * 26 + (ord($ch) - 64);
                    }
                    $type = (string) $c['t'];
                    $value = match ($type) {
                        's' => $strings[(int) $c->v] ?? '',
                        'inlineStr' => (string) ($c->is->t ?? ''),
                        default => (string) $c->v,
                    };
                    $cells[max(0, $col - 1)] = $value;
                }
                if ($cells) {
                    $max = max(array_keys($cells));
                    $out[] = array_map(fn ($i) => $cells[$i] ?? '', range(0, $max));
                }
            }

            return $out;
        } finally {
            $zip->close();
        }
    }
}
