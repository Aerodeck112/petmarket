<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Import\ImageDownloader;
use App\Services\Import\SupplierBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PamasBatchTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'test-ean-lot';

    private array $downloaded = [];

    protected function tearDown(): void
    {
        File::deleteDirectory(SupplierBatch::root().'/'.self::FIXTURE);
        File::deleteDirectory(public_path('uploads/products/test'));
        File::deleteDirectory(public_path('uploads/products/pamas'));
        foreach ($this->downloaded as $f) {
            @unlink(public_path('uploads/'.$f));
            @unlink(public_path('uploads/'.preg_replace('/\.webp$/', '-400.webp', $f)));
        }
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

    public function test_remote_images_show_at_once_and_the_scheduler_copies_them_dropping_missing_ones(): void
    {
        $this->tree(['accesorii/jucarii']);
        File::ensureDirectoryExists(SupplierBatch::root().'/'.self::FIXTURE);
        file_put_contents(SupplierBatch::root().'/'.self::FIXTURE.'/batch.json', json_encode(['id' => self::FIXTURE, 'title' => 'Test', 'items' => [[
            'publish_order' => 1, 'sku' => 'J-1', 'gtin' => '4006381333931', 'name' => 'Jucarie', 'slug' => 'jucarie', 'categories' => ['accesorii/jucarii'],
            'price_gross' => 9.99, 'vat_pct' => 21, 'images' => [],
            'image_urls' => ['https://cdn.test/a.jpg', 'https://cdn.test/lipsa.jpg', 'https://cdn.test/pagina.jpg'],
        ]]]));
        app(SupplierBatch::class)->import(self::FIXTURE);
        $product = Product::query()->where('sku', 'J-1')->firstOrFail();
        // Inainte de copiere, poza se afiseaza de la furnizor.
        $this->assertSame('https://cdn.test/a.jpg', $product->images()->orderBy('sort')->first()->url());

        $gd = imagecreatetruecolor(20, 10);
        ob_start();
        imagejpeg($gd);
        $jpeg = ob_get_clean();
        Http::fake([
            'cdn.test/a.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
            'cdn.test/lipsa.jpg' => Http::response('nu', 404, ['Content-Type' => 'text/html']),
            'cdn.test/pagina.jpg' => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']),
        ]);
        $this->assertSame(3, app(ImageDownloader::class)->pending(true));
        [$ok, $failed, $blocked] = app(ImageDownloader::class)->run(10, 0, true);

        $this->assertSame([1, 2, false], [$ok, $failed, $blocked]);
        $images = $product->images()->get();
        $this->assertCount(1, $images);
        $this->downloaded[] = $images[0]->path;
        $this->assertFileExists(public_path('uploads/'.$images[0]->path));
        $this->assertFileExists(public_path('uploads/'.preg_replace('/\.webp$/', '-400.webp', $images[0]->path)));
        $this->assertSame(0, app(ImageDownloader::class)->pending(true));

        // Reluarea importului nu dubleaza si nu sterge pozele deja copiate.
        app(SupplierBatch::class)->import(self::FIXTURE);
        $this->assertSame(1, ProductImage::query()->where('product_id', $product->id)->count());
    }
}
