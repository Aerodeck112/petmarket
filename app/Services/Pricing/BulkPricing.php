<?php

namespace App\Services\Pricing;

use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\PriceChangeItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Modificari de pret in bloc pe tot catalogul, pe categorii (cu subcategoriile lor) sau pe branduri:
 * scumpire / ieftinire cu procent sau suma fixa, promotii cu procent sau suma, incheierea promotiilor.
 * Fiecare aplicare pastreaza preturile vechi (price_change_items), deci se poate anula.
 *
 * Parametri ($p): categories (id-uri), brands (id-uri), only_published, action, direction (up/down),
 * value (procent sau lei), rounding, include_sale, starts_at, ends_at, skip_on_sale.
 * Sumele din baza de date sunt in bani.
 */
class BulkPricing
{
    public const ACTIONS = [
        'percent' => 'Modifică prețul cu un procent',
        'amount' => 'Modifică prețul cu o sumă fixă',
        'promo_percent' => 'Promoție: reducere procentuală',
        'promo_amount' => 'Promoție: reducere cu o sumă fixă',
        'end_promo' => 'Încheie promoțiile',
    ];

    public const ROUNDING = [
        'none' => 'Fără rotunjire (exact, la ban)',
        'leu' => 'La leu întreg (ex. 123,40 → 123,00)',
        '99' => 'Terminație ,99 (ex. 123,40 → 123,99)',
        '90' => 'Terminație ,90 (ex. 123,40 → 123,90)',
    ];

    /** Produsele vizate: toate, sau cele din categoriile alese (cu subcategorii) si/sau ale brandurilor alese. */
    public function products(array $p): Builder
    {
        $q = Product::query();
        $categories = $this->categoryIds((array) ($p['categories'] ?? []));
        if ($categories !== null) {
            $q->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $categories));
        }
        $brands = array_filter(array_map('intval', (array) ($p['brands'] ?? [])));
        if ($brands) {
            $q->whereIn('brand_id', $brands);
        }
        if (! empty($p['only_published'])) {
            $q->where('status', 'published');
        }

        return $q;
    }

    /** Categoriile alese plus toate subcategoriile lor; null = fara filtru de categorie. */
    public function categoryIds(array $ids): ?array
    {
        $ids = array_filter(array_map('intval', $ids));
        if (! $ids) {
            return null;
        }
        $paths = Category::query()->whereIn('id', $ids)->pluck('path')->all();

        return Category::query()->where(function ($q) use ($paths) {
            foreach ($paths as $path) {
                $q->orWhere('path', $path)->orWhere('path', 'like', $path.'/%');
            }
        })->pluck('id')->all() ?: [0];
    }

    /**
     * Noile valori pentru un produs simplu sau o varianta, sau null daca nu se schimba nimic.
     *
     * @return array{regular_price: ?int, sale_price: ?int, sale_starts_at: ?Carbon, sale_ends_at: ?Carbon}|null
     */
    public function compute(Model $target, array $p): ?array
    {
        $regular = $target->regular_price === null ? null : (int) $target->regular_price;
        $sale = $target->sale_price === null ? null : (int) $target->sale_price;
        $starts = $target->sale_starts_at;
        $ends = $target->sale_ends_at;
        $value = (float) ($p['value'] ?? 0);
        $sign = ($p['direction'] ?? 'up') === 'down' ? -1 : 1;
        $rounding = $p['rounding'] ?? 'none';

        if ($regular === null || $regular <= 0) {
            return null;
        }

        switch ($p['action'] ?? '') {
            case 'percent':
            case 'amount':
                if ($value <= 0) {
                    return null;
                }
                $change = fn (int $price) => $p['action'] === 'percent'
                    ? (int) round($price * (1 + $sign * $value / 100))
                    : $price + $sign * (int) round($value * 100);
                $newRegular = $this->round($change($regular), $rounding);
                $newSale = $sale;
                if ($sale !== null && ($p['include_sale'] ?? true)) {
                    $newSale = $this->round($change($sale), $rounding);
                }
                if ($newRegular <= 0 || ($newSale !== null && $newSale <= 0)) {
                    return null;
                }
                if ($newSale !== null && $newSale >= $newRegular) {
                    [$newSale, $starts, $ends] = [null, null, null];
                }
                break;

            case 'promo_percent':
            case 'promo_amount':
                if ($value <= 0 || (! empty($p['skip_on_sale']) && $target->saleIsActive())) {
                    return null;
                }
                $newRegular = $regular;
                $newSale = $p['action'] === 'promo_percent'
                    ? (int) round($regular * (1 - min($value, 99) / 100))
                    : $regular - (int) round($value * 100);
                $newSale = $this->round($newSale, $rounding);
                if ($newSale <= 0 || $newSale >= $regular) {
                    return null;
                }
                $starts = ! empty($p['starts_at']) ? Carbon::parse($p['starts_at']) : null;
                $ends = ! empty($p['ends_at']) ? Carbon::parse($p['ends_at']) : null;
                break;

            case 'end_promo':
                if ($sale === null) {
                    return null;
                }
                [$newRegular, $newSale, $starts, $ends] = [$regular, null, null, null];
                break;

            default:
                return null;
        }

        $new = ['regular_price' => $newRegular, 'sale_price' => $newSale, 'sale_starts_at' => $starts, 'sale_ends_at' => $ends];
        $same = $newRegular === $regular && $newSale === $sale
            && $this->sameTime($starts, $target->sale_starts_at) && $this->sameTime($ends, $target->sale_ends_at);

        return $same ? null : $new;
    }

    public function round(int $price, string $mode): int
    {
        return match ($mode) {
            'leu' => max(100, (int) round($price / 100) * 100),
            '99' => intdiv($price, 100) * 100 + 99,
            '90' => intdiv($price, 100) * 100 + 90,
            default => $price,
        };
    }

    /**
     * Previzualizare: cate produse sunt vizate, cate se schimba si primele exemple.
     *
     * @return array{products: int, changed: int, sample: list<array{name: string, old: string, new: string}>}
     */
    public function preview(array $p, int $sample = 12): array
    {
        $products = 0;
        $changed = 0;
        $rows = [];
        $this->products($p)->with('variants')->chunkById(500, function ($chunk) use ($p, $sample, &$products, &$changed, &$rows) {
            foreach ($chunk as $product) {
                $products++;
                foreach ($this->targets($product) as [$target, $label]) {
                    $new = $this->compute($target, $p);
                    if (! $new) {
                        continue;
                    }
                    $changed++;
                    if (count($rows) < $sample) {
                        $rows[] = ['name' => $label, 'old' => $this->describe($target->regular_price, $target->sale_price), 'new' => $this->describe($new['regular_price'], $new['sale_price'])];
                    }
                }
            }
        });

        return ['products' => $products, 'changed' => $changed, 'sample' => $rows];
    }

    /** Aplica modificarea si o salveaza in istoric. Returneaza null daca nu s-a schimbat niciun pret. */
    public function apply(array $p, ?string $description = null, ?int $userId = null): ?PriceChange
    {
        @set_time_limit(300);

        return DB::transaction(function () use ($p, $description, $userId) {
            $change = PriceChange::query()->create([
                'user_id' => $userId, 'description' => $description ?: $this->summary($p), 'params' => $p, 'products_count' => 0,
            ]);
            $count = 0;
            $this->products($p)->with('variants')->chunkById(300, function ($chunk) use ($p, $change, &$count) {
                foreach ($chunk as $product) {
                    $touched = false;
                    foreach ($this->targets($product) as [$target]) {
                        $new = $this->compute($target, $p);
                        if (! $new) {
                            continue;
                        }
                        PriceChangeItem::query()->create([
                            'price_change_id' => $change->id, 'product_id' => $product->id,
                            'product_variant_id' => $target instanceof ProductVariant ? $target->id : null,
                            'old_regular' => $target->regular_price, 'old_sale' => $target->sale_price,
                            'old_sale_starts_at' => $target->sale_starts_at, 'old_sale_ends_at' => $target->sale_ends_at,
                            'new_regular' => $new['regular_price'], 'new_sale' => $new['sale_price'],
                            'new_sale_starts_at' => $new['sale_starts_at'], 'new_sale_ends_at' => $new['sale_ends_at'],
                        ]);
                        $target->fill($new)->save();
                        $touched = true;
                    }
                    if ($touched) {
                        $count++;
                        if ($product->isVariable()) {
                            $product->syncFromVariants();
                        }
                    }
                }
            });
            if ($count === 0) {
                $change->delete();

                return null;
            }
            $change->update(['products_count' => $count]);

            return $change;
        });
    }

    /**
     * Anuleaza o modificare: pune inapoi preturile vechi. Produsele modificate intre timp (din fisa produsului sau
     * de o alta modificare in bloc) raman neatinse si sunt numarate in reverted_skipped.
     */
    public function revert(PriceChange $change): PriceChange
    {
        @set_time_limit(300);

        return DB::transaction(function () use ($change) {
            $skipped = 0;
            $variable = [];
            $change->items()->with(['product', 'variant'])->chunkById(300, function ($items) use (&$skipped, &$variable) {
                foreach ($items as $item) {
                    $target = $item->product_variant_id ? $item->variant : $item->product;
                    if (! $target) {
                        continue;
                    }
                    $current = $target->regular_price === null ? null : (int) $target->regular_price;
                    $currentSale = $target->sale_price === null ? null : (int) $target->sale_price;
                    if ($current !== $item->new_regular || $currentSale !== $item->new_sale) {
                        $skipped++;

                        continue;
                    }
                    $target->fill([
                        'regular_price' => $item->old_regular, 'sale_price' => $item->old_sale,
                        'sale_starts_at' => $item->old_sale_starts_at, 'sale_ends_at' => $item->old_sale_ends_at,
                    ]);
                    // Listele furnizorilor pot corecta si cota de TVA a produsului; anularea o pune la loc.
                    if (! $item->product_variant_id && $item->old_vat_rate !== $item->new_vat_rate) {
                        $target->vat_rate = $item->old_vat_rate;
                    }
                    $target->save();
                    if ($item->product_variant_id) {
                        $variable[$item->product_id] = true;
                    }
                }
            });
            Product::query()->whereIn('id', array_keys($variable))->get()->each->syncFromVariants();
            $change->update(['reverted_at' => now(), 'reverted_skipped' => $skipped]);

            return $change;
        });
    }

    /** Descrierea pentru istoric: „Echipamente veterinare: +10%, rotunjire ,99”. */
    public function summary(array $p): string
    {
        $scope = [];
        $categories = array_filter((array) ($p['categories'] ?? []));
        if ($categories) {
            $scope[] = Category::query()->whereIn('id', $categories)->orderBy('path')->pluck('name')->implode(', ');
        }
        $brands = array_filter((array) ($p['brands'] ?? []));
        if ($brands) {
            $scope[] = 'brand '.Brand::query()->whereIn('id', $brands)->orderBy('name')->pluck('name')->implode(', ');
        }
        $scope = $scope ? implode(' · ', $scope) : 'Toate produsele';
        $value = rtrim(rtrim(number_format((float) ($p['value'] ?? 0), 2, ',', '.'), '0'), ',');
        $sign = ($p['direction'] ?? 'up') === 'down' ? '−' : '+';
        $what = match ($p['action'] ?? '') {
            'percent' => $sign.$value.'%',
            'amount' => $sign.$value.' lei',
            'promo_percent' => 'promoție −'.$value.'%',
            'promo_amount' => 'promoție −'.$value.' lei',
            'end_promo' => 'promoții încheiate',
            default => '',
        };
        if (in_array($p['action'] ?? '', ['promo_percent', 'promo_amount'], true) && (! empty($p['starts_at']) || ! empty($p['ends_at']))) {
            $what .= ' ('.(! empty($p['starts_at']) ? Carbon::parse($p['starts_at'])->format('d.m.Y') : 'de acum')
                .' – '.(! empty($p['ends_at']) ? Carbon::parse($p['ends_at'])->format('d.m.Y') : 'nelimitat').')';
        }
        if (($p['rounding'] ?? 'none') !== 'none' && ($p['action'] ?? '') !== 'end_promo') {
            $what .= ', rotunjire '.['leu' => 'la leu', '99' => ',99', '90' => ',90'][$p['rounding']];
        }

        return $scope.': '.$what;
    }

    /** @return list<array{0: Product|ProductVariant, 1: string}> */
    private function targets(Product $product): array
    {
        if (! $product->isVariable()) {
            return [[$product, $product->name]];
        }

        return $product->variants->map(fn (ProductVariant $v) => [$v->setRelation('product', $product), $product->name.' – '.$v->displayLabel()])->all();
    }

    private function describe(?int $regular, ?int $sale): string
    {
        return $sale !== null ? money($sale).' (din '.money($regular).')' : money($regular);
    }

    private function sameTime($a, $b): bool
    {
        return ($a === null && $b === null) || ($a !== null && $b !== null && Carbon::parse($a)->equalTo(Carbon::parse($b)));
    }
}
