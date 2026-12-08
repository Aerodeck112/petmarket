<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Filament\Pages\PriceManager;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\Product;
use App\Services\Pricing\BulkPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PriceManagerTest extends TestCase
{
    use RefreshDatabase;

    private function category(string $name, ?Category $parent = null): Category
    {
        return Category::query()->create(['name' => $name, 'slug' => str($name)->slug(), 'parent_id' => $parent?->id]);
    }

    private function make(string $name, int $regular, ?int $sale = null, array $categories = [], ?Brand $brand = null): Product
    {
        $p = Product::query()->create(['name' => $name, 'slug' => str($name)->slug(), 'status' => 'published', 'regular_price' => $regular,
            'sale_price' => $sale, 'brand_id' => $brand?->id]);
        $p->categories()->attach(collect($categories)->pluck('id'));

        return $p;
    }

    private function params(array $p): array
    {
        return $p + ['categories' => [], 'brands' => [], 'only_published' => false, 'direction' => 'up', 'rounding' => 'none', 'include_sale' => true];
    }

    public function test_percent_change_on_a_category_includes_subcategories_and_sale_prices(): void
    {
        $this->seedShop();
        $equipment = $this->category('Echipamente test');
        $dental = $this->category('Stomatologie test', $equipment);
        $food = $this->category('Hrana test');
        $a = $this->make('Detartraj', 10000, null, [$dental]);
        $b = $this->make('Masa inox', 20000, 18000, [$equipment]);
        $c = $this->make('Hrana uscata', 5000, null, [$food]);

        $change = app(BulkPricing::class)->apply($this->params(['categories' => [$equipment->id], 'action' => 'percent', 'value' => 10]));

        $this->assertSame(2, $change->products_count);
        $this->assertSame([11000, 11000], [$a->fresh()->regular_price, $a->fresh()->price]);
        $this->assertSame([22000, 19800, 19800], [$b->fresh()->regular_price, $b->fresh()->sale_price, $b->fresh()->price]);
        $this->assertSame(5000, $c->fresh()->regular_price);
        $this->assertSame(11000, \App\Models\PriceHistory::query()->where('product_id', $a->id)->latest('id')->value('price'));

        // anularea pune inapoi preturile, mai putin produsul schimbat intre timp din fisa lui
        $b->fresh()->update(['regular_price' => 25000]);
        app(BulkPricing::class)->revert($change->fresh());
        $this->assertSame(10000, $a->fresh()->regular_price);
        $this->assertSame(25000, $b->fresh()->regular_price);
        $this->assertSame(1, $change->fresh()->reverted_skipped);
        $this->assertNotNull($change->fresh()->reverted_at);
    }

    public function test_amount_rounding_brand_filter_promotions_and_ending_them(): void
    {
        $this->seedShop();
        $royal = Brand::query()->create(['name' => 'Royal Test', 'slug' => 'royal-test']);
        $other = Brand::query()->create(['name' => 'Alt brand', 'slug' => 'alt-brand']);
        $food = $this->category('Hrana test');
        $toys = $this->category('Jucarii test');
        $r1 = $this->make('Royal hrana', 12340, null, [$food], $royal);
        $r2 = $this->make('Royal jucarie', 5000, null, [$toys], $royal);
        $o1 = $this->make('Alt hrana', 8000, null, [$food], $other);
        $pricing = app(BulkPricing::class);

        // scadere cu 5 lei, cu terminatie ,99, doar brandul ales din categoria aleasa
        $pricing->apply($this->params(['categories' => [$food->id], 'brands' => [$royal->id], 'action' => 'amount', 'direction' => 'down', 'value' => 5, 'rounding' => '99']));
        $this->assertSame([11899, 5000, 8000], [$r1->fresh()->regular_price, $r2->fresh()->regular_price, $o1->fresh()->regular_price]);

        // promotie -20% pe brand, cu interval; produsele deja in promotie pot fi sarite
        $o1->fresh()->update(['sale_price' => 7000]);
        $pricing->apply($this->params(['brands' => [$royal->id, $other->id], 'action' => 'promo_percent', 'value' => 20, 'skip_on_sale' => true,
            'starts_at' => now()->subHour()->toDateTimeString(), 'ends_at' => now()->addWeek()->toDateTimeString()]));
        $this->assertSame([9519, true], [$r1->fresh()->sale_price, $r1->fresh()->on_sale]);
        $this->assertSame(4000, $r2->fresh()->sale_price);
        $this->assertSame(7000, $o1->fresh()->sale_price);
        $this->assertTrue($r1->fresh()->sale_ends_at->isFuture());

        // incheierea promotiilor pe tot catalogul
        $end = $pricing->apply($this->params(['action' => 'end_promo']));
        $this->assertSame(3, $end->products_count);
        $this->assertSame([null, 11899], [$r1->fresh()->sale_price, $r1->fresh()->price]);

        // o scadere care ar duce pretul la zero nu se aplica
        $this->assertNull($pricing->apply($this->params(['brands' => [$royal->id], 'action' => 'amount', 'direction' => 'down', 'value' => 1000])));
    }

    public function test_update_0_1_6_raises_veterinary_equipment_by_10_percent_once(): void
    {
        $this->seedShop();
        $equipment = Category::query()->create(['name' => 'Echipamente veterinare', 'slug' => 'echipamente-veterinare']);
        $consumables = $this->category('Consumabile', $equipment);
        $item = $this->make('Manusi examinare', 4990, null, [$consumables]);
        $other = $this->make('Hrana caini', 4990);

        (require database_path('migrations/2026_12_08_000002_raise_veterinary_equipment_prices.php'))->up();

        $this->assertSame(5489, $item->fresh()->regular_price);
        $this->assertSame(4990, $other->fresh()->regular_price);
        $this->assertSame(1, PriceChange::query()->count());
    }

    public function test_admin_page_previews_applies_and_reverts(): void
    {
        $this->seedShop();
        $food = $this->category('Hrana test');
        $p = $this->make('Hrana uscata', 10000, null, [$food]);
        $admin = $this->staff(Role::Admin);
        $this->actingAs($admin)->get('/admin/price-manager')->assertOk()->assertSee('Gestiune prețuri')->assertSee('Istoricul modificărilor');
        $this->actingAs($this->staff(Role::Warehouse))->get('/admin/price-manager')->assertForbidden();

        $page = Livewire::actingAs($admin)->test(PriceManager::class)
            ->fillForm(['categories' => [$food->id], 'action' => 'percent', 'direction' => 'down', 'value' => 15])
            ->call('previewChanges')
            ->assertSee('100,00')->assertSee('85,00');
        $page->callAction('apply');
        $this->assertSame(8500, $p->fresh()->regular_price);

        $change = PriceChange::query()->firstOrFail();
        $page->callAction('revert', arguments: ['change' => $change->id]);
        $this->assertSame(10000, $p->fresh()->regular_price);
    }
}
