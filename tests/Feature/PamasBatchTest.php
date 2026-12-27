<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\Import\SupplierBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PamasBatchTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'test-ean-lot';

    protected function tearDown(): void
    {
        File::deleteDirectory(SupplierBatch::root().'/'.self::FIXTURE);
        File::deleteDirectory(public_path('uploads/products/test'));
        File::deleteDirectory(public_path('uploads/products/pamas'));
        parent::tearDown();
    }

    private function tree(array $paths): void
    {
        foreach ($paths as $path) {
            $parent = null;
            foreach (explode('/', $path) as $slug) {
                $parent = Category::query()->firstOrCreate(['slug' => $slug, 'parent_id' => $parent?->id], ['name' => ucfirst($slug)]);
            }
        }
    }

    public function test_same_ean_on_site_is_a_conflict_and_the_ean_is_saved_on_new_products(): void
    {
        $this->tree(['hrana/caini-hrana']);
        $existing = Product::query()->create(['name' => 'Hrana veche', 'slug' => 'hrana-veche', 'sku' => 'ALT-1', 'gtin' => '0074198614387', 'status' => 'published', 'regular_price' => 5000]);
        File::ensureDirectoryExists(SupplierBatch::root().'/'.self::FIXTURE);
        $item = fn (string $sku, string $gtin, string $name) => ['publish_order' => 1, 'sku' => $sku, 'gtin' => $gtin, 'name' => $name, 'slug' => str($name)->slug()->value(),
            'brand' => 'Test', 'categories' => ['hrana/caini-hrana'], 'price_gross' => 10.5, 'vat_pct' => 11, 'description_html' => '<p>Text</p><p>Constituenți analitici</p><p>• Proteine 20%</p>', 'images' => []];
        file_put_contents(SupplierBatch::root().'/'.self::FIXTURE.'/batch.json', json_encode(['id' => self::FIXTURE, 'title' => 'Test', 'items' => [
            $item('9054', '74198614387', 'Aceeasi hrana alt cod'),
            $item('NOU-1', '4006381333931', 'Produs nou'),
        ]]));

        $report = app(SupplierBatch::class)->import(self::FIXTURE);

        $this->assertSame(['total' => 2, 'conflict' => 1, 'creat' => 1], $report['counts']);
        $this->assertSame(5000, $existing->fresh()->regular_price);
        $new = Product::query()->where('sku', 'NOU-1')->firstOrFail();
        $this->assertSame('4006381333931', $new->gtin);
        $this->assertStringContainsString('<h2>Constituenți analitici</h2>', $new->description);
        $this->assertSame(1, app(SupplierBatch::class)->publish(self::FIXTURE));
        $this->assertSame('published', $new->fresh()->status);
    }

    public function test_pamas_batch_prices_are_list_price_plus_15_percent_and_import_publishes_everything_once(): void
    {
        $file = SupplierBatch::root().'/pamas-2026-12/batch.json';
        if (! is_file($file)) {
            $this->markTestSkipped('Lotul Pamas nu este în repo-ul public; vine în pachetul de actualizare.');
        }
        $data = json_decode(file_get_contents($file), true);
        foreach ($data['items'] as $it) {
            $list = (int) round(((float) $it['source']['list_price_gross']) * 100);
            $this->assertSame(intdiv($list * 115, 100), (int) round($it['price_gross'] * 100), $it['sku']);
        }
        $this->tree(collect($data['items'])->pluck('categories')->flatten()->unique()->all());

        $report = app(SupplierBatch::class)->import('pamas-2026-12');
        app(SupplierBatch::class)->publish('pamas-2026-12');

        $this->assertSame(count($data['items']), $report['counts']['creat'] ?? 0);
        $this->assertSame(count($data['items']), Product::query()->where('import_batch', 'pamas-2026-12')->where('status', 'published')->count());
        $again = app(SupplierBatch::class)->import('pamas-2026-12');
        $this->assertSame(count($data['items']), $again['counts']['publicat'] ?? 0);
        $this->assertSame(count($data['items']), Product::query()->where('import_batch', 'pamas-2026-12')->count());
    }
}
