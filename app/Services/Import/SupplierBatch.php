<?php

namespace App\Services\Import;

use App\Enums\StockStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Support\Html;
use App\Support\UnitPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Loturi de produse de la furnizori, pregatite in database/seeders/data/batches/{lot}/batch.json (+ imagini WebP).
 *
 * - check():    raport pe SKU, fara nicio scriere (dry-run): nou / de actualizat / neschimbat / conflict / eroare.
 * - import():   creeaza produsele ca CIORNE, „stoc epuizat”, in ordinea publish_order. Idempotent dupa SKU: a doua
 *               rulare actualizeaza doar ciornele aceluiasi lot si nu dubleaza nimic. Produsele existente pe site
 *               (alt SKU/slug/nume, alt lot sau deja publicate) NU sunt atinse: apar ca conflicte in raport.
 * - rollback(): sterge definitiv produsele lotului care sunt inca ciorne (cu imaginile lor); cele publicate raman.
 *
 * Preturile din lot sunt preturi finale cu TVA (price_gross), deja calculate cu adaosul furnizorului; nu se mai
 * adauga TVA. Publicarea si punerea in stoc raman decizia administratorului (Produse → filtru „Lot import”).
 */
class SupplierBatch
{
    /** Paragrafele din fisele furnizorului care sunt de fapt titluri de sectiune. */
    private const HEADINGS = [
        'compozitie', 'ingrediente', 'conditii de depozitare', 'prezentare ambalaj', 'prezentarea ambalajului', 'contraindicatii',
        'mod de administrare', 'mod de utilizare', 'instructiuni de administrare', 'indicatii', 'indicatii terapeutice',
        'doza recomandata si mod de administrare', 'doza recomandata', 'doze', 'doza', 'descriere', 'descrierea produsului',
        'ghid de hranire', 'ghid de hranire (g/zi)', 'constituenti analitici', 'beneficii asupra sanatatii', 'cantitati recomandate pentru imbaiere',
    ];

    private const VAT = [0, 11, 21];

    public static function root(): string
    {
        return database_path('seeders/data/batches');
    }

    /** @return array<string, string> id => titlu */
    public static function available(): array
    {
        $out = [];
        foreach (glob(self::root().'/*/batch.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data) && isset($data['id'])) {
                $out[$data['id']] = $data['title'] ?? $data['id'];
            }
        }
        ksort($out);

        return $out;
    }

    public function load(string $id): array
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $id) || ! is_file($file = self::root()."/{$id}/batch.json")) {
            throw new RuntimeException("Lotul „{$id}” nu există.");
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data) || ($data['id'] ?? null) !== $id || ! is_array($data['items'] ?? null)) {
            throw new RuntimeException("Fișierul lotului „{$id}” nu este valid.");
        }
        usort($data['items'], fn ($a, $b) => ($a['publish_order'] ?? PHP_INT_MAX) <=> ($b['publish_order'] ?? PHP_INT_MAX));

        return $data;
    }

    /** Raportul fara scriere. @return array{batch:array,rows:list<array>,counts:array<string,int>} */
    public function check(string $id): array
    {
        return $this->run($id, false);
    }

    /** @return array{batch:array,rows:list<array>,counts:array<string,int>} */
    public function import(string $id): array
    {
        @set_time_limit(600);

        return $this->run($id, true);
    }

    /** Publica ciornele lotului si le pune in stoc (aprobarea administratorului). Returneaza cate au fost publicate. */
    public function publish(string $id): int
    {
        $this->load($id);
        $n = 0;
        Product::query()->where('import_batch', $id)->where('status', 'draft')->each(function (Product $p) use (&$n) {
            $p->update(['status' => 'published', 'stock_status' => StockStatus::InStock, 'manage_stock' => false]);
            $n++;
        });

        return $n;
    }

    /** @return array{deleted:int,kept:int} */
    public function rollback(string $id): array
    {
        $this->load($id);
        $deleted = 0;
        Product::withTrashed()->where('import_batch', $id)->where('status', 'draft')->with('images')->chunkById(100, function ($products) use (&$deleted) {
            foreach ($products as $product) {
                foreach ($product->images as $image) {
                    $this->deleteImageFiles($image->path);
                }
                $product->forceDelete();
                $deleted++;
            }
        });

        return ['deleted' => $deleted, 'kept' => Product::withTrashed()->where('import_batch', $id)->count()];
    }

    private function run(string $id, bool $write): array
    {
        $batch = $this->load($id);
        $dir = self::root()."/{$id}";
        $paths = Category::query()->pluck('id', 'path');
        $rows = [];
        $seen = [];

        foreach ($batch['items'] as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            $row = [
                'order' => $item['publish_order'] ?? null, 'sku' => $sku, 'name' => (string) ($item['name'] ?? ''),
                'price' => isset($item['price_gross']) ? (float) $item['price_gross'] : null, 'vat' => $item['vat_pct'] ?? null,
                'status' => 'nou', 'message' => '', 'notes' => array_values((array) ($item['notes'] ?? [])), 'product_id' => null,
            ];

            try {
                $errors = $this->validate($item, $dir, $paths->all(), $seen);
                $seen[] = $sku;
                if ($errors) {
                    $rows[] = ['status' => 'eroare', 'message' => implode(' ', $errors)] + $row;

                    continue;
                }

                [$state, $product, $message] = $this->match($item, $id);
                $row['product_id'] = $product?->id;
                if ($state !== 'ok') {
                    $rows[] = ['status' => $state, 'message' => $message] + $row;

                    continue;
                }

                if (! $write) {
                    $row['status'] = $product ? ($this->wouldChange($product, $item, $paths->all()) ? 'de actualizat' : 'neschimbat') : 'nou';
                    $rows[] = $row;

                    continue;
                }

                $result = DB::transaction(fn () => $this->save($product, $item, $id, $dir, $paths->all()));
                $row['product_id'] = $result['id'];
                $row['status'] = $product ? ($result['changed'] ? 'actualizat' : 'neschimbat') : 'creat';
                $rows[] = $row;
            } catch (\Throwable $e) {
                report($e);
                $rows[] = ['status' => 'eroare', 'message' => $e->getMessage()] + $row;
            }
        }

        $counts = ['total' => count($rows)] + array_count_values(array_column($rows, 'status'));

        return ['batch' => collect($batch)->except('items')->all(), 'rows' => $rows, 'counts' => $counts];
    }

    /** @return list<string> */
    private function validate(array $item, string $dir, array $paths, array $seen): array
    {
        $errors = [];
        $sku = trim((string) ($item['sku'] ?? ''));
        if ($sku === '' || mb_strlen($sku) > 64) {
            $errors[] = 'SKU lipsă.';
        } elseif (in_array($sku, $seen, true)) {
            $errors[] = 'SKU repetat în lot.';
        }
        if (trim((string) ($item['name'] ?? '')) === '' || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) ($item['slug'] ?? ''))) {
            $errors[] = 'Nume sau adresă (slug) lipsă.';
        }
        $price = $item['price_gross'] ?? null;
        if (! is_numeric($price) || $price <= 0 || $price > 100000) {
            $errors[] = 'Preț invalid.';
        }
        if (! in_array((int) ($item['vat_pct'] ?? -1), self::VAT, true)) {
            $errors[] = 'Cotă TVA invalidă.';
        }
        if (! array_filter((array) ($item['categories'] ?? []), fn ($p) => isset($paths[$p]))) {
            $errors[] = 'Nicio categorie existentă.';
        }
        foreach ((array) ($item['images'] ?? []) as $img) {
            $file = (string) ($img['file'] ?? '');
            if (! preg_match('#^images/[A-Za-z0-9._-]+\.webp$#', $file) || ! is_file($dir.'/'.$file)) {
                $errors[] = "Imagine lipsă: {$file}.";
            }
        }

        $urls = (array) ($item['image_urls'] ?? []);
        if (count($urls) > 8 || array_filter($urls, fn ($u) => ! is_string($u) || ! preg_match('#^https://[^\s"<>]+$#', $u))) {
            $errors[] = 'Adrese de imagini invalide.';
        }

        return $errors;
    }

    /**
     * Cauta produsul pe site. @return array{0:string,1:?Product,2:string} ['ok'|'conflict', produsul lotului daca exista, mesaj]
     */
    private function match(array $item, string $id): array
    {
        $sku = trim((string) $item['sku']);
        $bySku = Product::withTrashed()->where('sku', $sku)->first();
        if ($bySku) {
            if ($bySku->import_batch !== $id) {
                return ['conflict', null, "SKU-ul există deja pe site („{$bySku->name}”) și nu provine din acest lot; neatins."];
            }
            if ($bySku->trashed()) {
                return ['conflict', null, 'Produsul lotului este în coșul de gunoi; restaurează-l sau șterge-l definitiv, apoi reia importul.'];
            }
            if ($bySku->status !== 'draft') {
                return ['publicat', $bySku, 'Deja publicat pe site; importul nu îl mai modifică.'];
            }

            return ['ok', $bySku, ''];
        }

        // Acelasi cod de bare (EAN) inseamna acelasi produs, chiar daca SKU-ul de pe site e altul.
        $gtin = preg_replace('/\D/', '', (string) ($item['gtin'] ?? ''));
        if ($gtin !== '') {
            $variants = array_unique([$gtin, ltrim($gtin, '0'), str_pad(ltrim($gtin, '0'), 13, '0', STR_PAD_LEFT), str_pad(ltrim($gtin, '0'), 14, '0', STR_PAD_LEFT)]);
            if ($other = Product::withTrashed()->whereIn('gtin', $variants)->where(fn ($q) => $q->whereNull('import_batch')->orWhere('import_batch', '!=', $id))->first()) {
                return ['conflict', null, "Același EAN există deja pe site: „{$other->name}” (#{$other->id}); neimportat, neatins."];
            }
        }

        foreach (array_filter([$item['existing_slug'] ?? null, $item['slug']]) as $slug) {
            if ($other = Product::withTrashed()->where('slug', $slug)->first()) {
                $price = $other->price !== null ? number_format($other->price / 100, 2, ',', '.').' lei' : '—';

                return ['conflict', null, "Produsul există deja pe site: „{$other->name}” (preț site {$price}, în lot ".number_format((float) $item['price_gross'], 2, ',', '.').' lei); neimportat, neatins.'];
            }
        }
        if ($other = Product::query()->where('name', trim((string) $item['name']))->first()) {
            return ['conflict', null, "Posibil duplicat: pe site există deja un produs cu același nume (#{$other->id}); neimportat."];
        }

        return ['ok', null, ''];
    }

    private function attributes(array $item, string $id, array $paths, bool $write = true): array
    {
        $short = trim((string) ($item['short_description'] ?? ''));

        return [
            'type' => 'simple',
            'name' => trim((string) $item['name']),
            'slug' => (string) $item['slug'],
            'sku' => trim((string) $item['sku']),
            'gtin' => preg_replace('/\D/', '', (string) ($item['gtin'] ?? '')) ?: null,
            'brand_id' => $this->brandId((string) ($item['brand'] ?? ''), $write),
            'short_description' => $short !== '' ? '<p>'.e($short).'</p>' : null,
            'description' => $this->description((string) ($item['description_html'] ?? ''), (string) $item['name']),
            'regular_price' => (int) round(((float) $item['price_gross']) * 100),
            'vat_rate' => (float) (int) $item['vat_pct'],
            'seo_title' => Str::limit(trim((string) ($item['seo_title'] ?? '')), 190, '') ?: null,
            'seo_description' => Str::limit(trim((string) ($item['seo_description'] ?? '')), 300, '') ?: null,
            'import_batch' => $id,
        ];
    }

    private function wouldChange(Product $product, array $item, array $paths): bool
    {
        $probe = clone $product;
        $probe->fill($this->attributes($item, (string) $product->import_batch, $paths, false));

        return $probe->isDirty()
            || $this->categoryIds($item, $paths) !== $product->categories()->pluck('categories.id')->map(fn ($v) => (int) $v)->sort()->values()->all()
            || $product->images()->count() !== count((array) ($item['images'] ?? [])) + (empty($item['images']) ? count((array) ($item['image_urls'] ?? [])) : 0);
    }

    /** @return array{id:int,changed:bool} */
    private function save(?Product $product, array $item, string $id, string $dir, array $paths): array
    {
        $attrs = $this->attributes($item, $id, $paths);
        $isNew = ! $product;
        $product ??= new Product([
            'status' => 'draft', 'stock_status' => StockStatus::OutOfStock, 'manage_stock' => false,
            'is_visible' => true, 'sold_online' => true, 'allow_backorders' => false,
        ]);
        $product->fill($attrs);
        $changed = $isNew || $product->isDirty();
        $product->save();

        // Categoriile: prima din lista este cea principala (pentru breadcrumb si URL).
        $ids = array_values(array_unique(array_filter(array_map(fn ($p) => isset($paths[$p]) ? (int) $paths[$p] : null, (array) $item['categories']))));
        $before = $product->categories()->pluck('categories.id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        if ($before !== $this->categoryIds($item, $paths)) {
            $product->categories()->sync(collect($ids)->mapWithKeys(fn ($cid, $i) => [$cid => ['is_primary' => $i === 0]])->all());
            $changed = true;
        }

        if ($product->net_quantity === null && UnitPrice::eligiblePaths((array) $item['categories']) && ($found = UnitPrice::detect($product->name))) {
            $product->forceFill(['net_quantity' => $found[0], 'net_unit' => $found[1]])->saveQuietly();
        }

        if (empty($item['images']) && ! empty($item['image_urls'])) {
            $changed = $this->linkRemoteImages($product, (array) $item['image_urls']) || $changed;
        } else {
            $changed = $this->syncImages($product, (array) ($item['images'] ?? []), $dir) || $changed;
        }

        return ['id' => $product->id, 'changed' => $changed];
    }

    /**
     * Pozele de la adresa furnizorului: se afiseaza de acolo imediat, iar cronul (ImageDownloader, doar pentru loturi)
     * le copiaza pe server, optimizate WebP. Pozele deja legate sau descarcate nu se ating.
     */
    private function linkRemoteImages(Product $product, array $urls): bool
    {
        if ($product->images()->exists()) {
            return false;
        }
        foreach (array_values($urls) as $i => $url) {
            ProductImage::query()->create(['product_id' => $product->id, 'source_url' => $url, 'alt' => $product->name, 'sort' => $i]);
        }

        return $urls !== [];
    }

    /** Copiaza imaginile lotului in public/uploads/products/{furnizor}/ (stocare permanenta), cu miniatura de 400 px. */
    private function syncImages(Product $product, array $images, string $dir): bool
    {
        $folder = 'products/'.Str::slug(Str::before($product->import_batch, '-')).'/';
        $wanted = [];
        foreach (array_values($images) as $i => $img) {
            $wanted[] = ['src' => $dir.'/'.$img['file'], 'path' => $folder.$product->slug.($i ? '-'.($i + 1) : '').'.webp', 'width' => $img['width'] ?? null, 'height' => $img['height'] ?? null];
        }
        $current = $product->images()->get();
        $same = $current->pluck('path')->all() === array_column($wanted, 'path')
            && collect($wanted)->every(fn ($w) => is_file(public_path('uploads/'.$w['path'])));
        if ($same) {
            return false;
        }

        foreach ($current as $image) {
            if (! in_array($image->path, array_column($wanted, 'path'), true)) {
                $this->deleteImageFiles($image->path);
            }
            $image->delete();
        }
        File::ensureDirectoryExists(public_path('uploads/'.$folder));
        foreach ($wanted as $i => $w) {
            File::copy($w['src'], public_path('uploads/'.$w['path']));
            $thumb = preg_replace('/\.webp$/', '-400.webp', $w['src']);
            if (is_file($thumb)) {
                File::copy($thumb, public_path('uploads/'.preg_replace('/\.webp$/', '-400.webp', $w['path'])));
            }
            ProductImage::query()->create([
                'product_id' => $product->id, 'path' => $w['path'], 'alt' => $product->name,
                'width' => $w['width'], 'height' => $w['height'], 'sort' => $i,
            ]);
        }

        return true;
    }

    private function deleteImageFiles(?string $path): void
    {
        if (! $path || ! str_starts_with($path, 'products/') || str_contains($path, '..')) {
            return;
        }
        foreach ([$path, preg_replace('/\.webp$/', '-400.webp', $path)] as $p) {
            if (is_file($f = public_path('uploads/'.$p))) {
                @unlink($f);
            }
        }
    }

    private function brandId(string $name, bool $write = true): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $brand = Brand::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if (! $brand && ! $write) {
            return null;
        }
        if (! $brand) {
            $slug = Str::slug($name) ?: 'brand';
            $base = $slug;
            for ($i = 2; Brand::query()->where('slug', $slug)->exists(); $i++) {
                $slug = "{$base}-{$i}";
            }
            $brand = Brand::query()->create(['name' => $name, 'slug' => $slug]);
        }

        return $brand->id;
    }

    /** @return list<int> */
    private function categoryIds(array $item, array $paths): array
    {
        return collect((array) $item['categories'])->map(fn ($p) => isset($paths[$p]) ? (int) $paths[$p] : null)->filter()->unique()->sort()->values()->all();
    }

    /**
     * Fisa furnizorului (export din Word) → HTML curat: fara antetul „Descrierea sumara a produsului” + numele repetat,
     * fara randurile „Categorie:” / „Producator:” (le arata deja pagina), titlurile de sectiune devin <h2>,
     * paragrafele cu „•” devin lista; la final trece prin sanitizarea obisnuita.
     */
    public function description(string $html, string $name): ?string
    {
        if (trim($html) === '') {
            return null;
        }
        preg_match_all('#<table\b.*?</table>|<p\b[^>]*>(.*?)</p>#is', $html, $m, PREG_SET_ORDER);
        $blocks = [];
        foreach ($m as $match) {
            $blocks[] = str_starts_with(strtolower($match[0]), '<table')
                ? ['table', $match[0]]
                : ['p', trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $match[1]];
        }

        // Antetul: tot ce e pana la „Descrierea sumara a produsului” inclusiv, plus numele repetat imediat dupa.
        foreach (array_slice($blocks, 0, 5, true) as $i => $b) {
            if ($b[0] === 'p' && preg_match('/^descriere(a)? sumara a produsului$/i', self::plain($b[1]))) {
                $blocks = array_slice($blocks, $i + 1);
                if (isset($blocks[0]) && $blocks[0][0] === 'p' && self::plain($blocks[0][1]) === self::plain($name)) {
                    array_shift($blocks);
                }
                break;
            }
        }

        $out = [];
        $list = [];
        $flush = function () use (&$out, &$list) {
            if ($list) {
                $out[] = '<ul>'.implode('', array_map(fn ($li) => '<li>'.e($li).'</li>', $list)).'</ul>';
                $list = [];
            }
        };
        foreach ($blocks as $b) {
            if ($b[0] === 'table') {
                $flush();
                $out[] = $b[1];

                continue;
            }
            $text = preg_replace('/\s+/u', ' ', $b[1]);
            if ($text === '' || preg_match('/^(categorie|producator)\s*:/i', self::plain($text))) {
                continue;
            }
            if (preg_match('/^[•·▪◦-]\s*(.+)$/u', $text, $li)) {
                $list[] = trim($li[1]);

                continue;
            }
            $flush();
            $key = rtrim(self::plain($text), ' :.');
            $out[] = in_array($key, self::HEADINGS, true) ? '<h2>'.e(rtrim($text, ' :')).'</h2>' : '<p>'.e($text).'</p>';
        }
        $flush();

        $clean = Html::clean(implode("\n", $out));

        return trim(strip_tags($clean)) !== '' ? $clean : null;
    }

    private static function plain(string $s): string
    {
        return mb_strtolower(trim(Str::ascii($s)));
    }
}
