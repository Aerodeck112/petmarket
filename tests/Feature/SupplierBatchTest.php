<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Filament\Pages\SupplierBatches;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Import\SupplierBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class SupplierBatchTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH = 'donavet-2026-12';

    protected function setUp(): void
    {
        parent::setUp();
        // Lotul (texte si imagini ale furnizorului) nu este in repo-ul public: vine in pachetul de actualizare.
        if (! is_file(SupplierBatch::root().'/'.self::BATCH.'/batch.json')) {
            $this->markTestSkipped('Lotul '.self::BATCH.' nu este prezent (se genereaza cu tools/catalog/build_donavet_batch.py).');
        }
        // Arborele de categorii folosit de lot (pe site exista deja; aici il construim din caile din lot).
        $data = json_decode(file_get_contents(SupplierBatch::root().'/'.self::BATCH.'/batch.json'), true);
        foreach (collect($data['items'])->pluck('categories')->flatten()->unique() as $path) {
            $parent = null;
            foreach (explode('/', $path) as $slug) {
                $parent = Category::query()->firstOrCreate(['slug' => $slug, 'parent_id' => $parent?->id], ['name' => ucfirst(str_replace('-', ' ', $slug))]);
            }
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path('uploads/products/donavet'));
        parent::tearDown();
    }

    private function batches(): SupplierBatch
    {
        return app(SupplierBatch::class);
    }

    public function test_check_is_a_dry_run_with_a_report_per_sku(): void
    {
        $report = $this->batches()->check(self::BATCH);

        $this->assertSame(79, $report['counts']['total']);
        $this->assertSame(79, $report['counts']['nou']);
        $this->assertSame(range(1, 79), array_column($report['rows'], 'order'));
        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Brand::query()->count());
        $this->assertSame(['verificari' => 22, 'blocate_medicamente' => 6, 'backlog_cercetare' => 809, 'randuri_excluse' => 474], $report['batch']['not_included']);
    }

    public function test_import_creates_drafts_out_of_stock_and_is_idempotent(): void
    {
        $first = $this->batches()->import(self::BATCH);
        $this->assertSame(['total' => 79, 'creat' => 79], $first['counts']);

        $second = $this->batches()->import(self::BATCH);
        $this->assertSame(['total' => 79, 'neschimbat' => 79], $second['counts']);
        $this->assertSame(79, Product::query()->count());
        $this->assertSame(79, Product::query()->where('import_batch', self::BATCH)->where('status', 'draft')->where('stock_status', 'outofstock')->count());
        $this->assertSame(0, Product::query()->published()->count());

        // Pretul din lot este final, cu TVA: nu se mai adauga TVA.
        $solo = Product::query()->where('sku', 'V00339')->firstOrFail();
        $this->assertSame(2170, $solo->regular_price);
        $this->assertSame(11.0, $solo->vat_rate);
        $this->assertSame('DRN', $solo->brand->name);
        $this->assertSame(['hrana/caini-hrana/hrana-monoproteica'], [$solo->categories()->wherePivot('is_primary', true)->first()->path]);
        $this->assertSame(21.0, Product::query()->where('sku', 'V00055')->value('vat_rate') * 1.0);

        // Imaginile sunt copiate in stocarea permanenta, cu miniatura.
        $image = $solo->images()->firstOrFail();
        $this->assertStringStartsWith('products/donavet/', $image->path);
        $this->assertFileExists(public_path('uploads/'.$image->path));
        $this->assertFileExists(public_path('uploads/'.preg_replace('/\.webp$/', '-400.webp', $image->path)));
        $this->assertSame(2, Product::query()->where('sku', 'V00395')->firstOrFail()->images()->count());

        // Descrierea: fara antetul fisei, cu titluri de sectiune, sanitizata.
        $this->assertStringContainsString('<h2>Compozitie</h2>', $solo->description);
        $this->assertStringNotContainsString('Descrierea sumara', $solo->description);
        $this->assertStringNotContainsString('Categorie:', $solo->description);
        $this->assertStringNotContainsString('<script', (string) Product::query()->pluck('description')->implode(''));
        $this->assertSame(2, Brand::query()->whereIn('name', ['DRN', 'ICF'])->count());
    }

    public function test_existing_products_are_conflicts_and_are_never_touched(): void
    {
        $existing = Product::query()->create(['name' => 'VetAria Hepatic caini talie mica', 'slug' => 'vetaria-hepatic-caini-talie-mica-si-pisici-30-capsule-twist-off', 'status' => 'published', 'regular_price' => 11348]);
        $sameSku = Product::query()->create(['name' => 'Alt produs', 'slug' => 'alt-produs', 'sku' => 'V00001', 'status' => 'published', 'regular_price' => 7683]);

        $report = $this->batches()->import(self::BATCH);

        $this->assertSame(2, $report['counts']['conflict']);
        $this->assertSame(77, $report['counts']['creat']);
        $this->assertSame(11348, $existing->fresh()->regular_price);
        $this->assertNull($existing->fresh()->import_batch);
        $this->assertSame('Alt produs', $sameSku->fresh()->name);
        $conflicts = collect($report['rows'])->where('status', 'conflict')->pluck('sku')->sort()->values()->all();
        $this->assertSame(['V00001', 'V00090'], $conflicts);
    }

    public function test_reimport_restores_drafts_but_leaves_published_products_alone(): void
    {
        $this->batches()->import(self::BATCH);
        $draft = Product::query()->where('sku', 'V00339')->firstOrFail();
        $draft->update(['regular_price' => 1]);
        $published = Product::query()->where('sku', 'V00055')->firstOrFail();
        $published->update(['status' => 'published', 'regular_price' => 15000]);

        $report = $this->batches()->import(self::BATCH);

        $this->assertSame(2170, $draft->fresh()->regular_price);
        $this->assertSame(15000, $published->fresh()->regular_price);
        $rows = collect($report['rows'])->keyBy('sku');
        $this->assertSame('actualizat', $rows['V00339']['status']);
        $this->assertSame('publicat', $rows['V00055']['status']);
    }

    public function test_rollback_deletes_only_the_drafts_of_the_batch(): void
    {
        $this->batches()->import(self::BATCH);
        $published = Product::query()->where('sku', 'V00055')->firstOrFail();
        $published->update(['status' => 'published']);
        $path = Product::query()->where('sku', 'V00339')->firstOrFail()->images()->value('path');

        $result = $this->batches()->rollback(self::BATCH);

        $this->assertSame(['deleted' => 78, 'kept' => 1], $result);
        $this->assertFileDoesNotExist(public_path('uploads/'.$path));
        $this->assertTrue($published->fresh()->exists);
        $this->assertSame(1, Product::withTrashed()->count());
    }

    public function test_admin_page_checks_imports_and_rolls_back(): void
    {
        $this->seedShop();
        $admin = $this->staff(Role::Admin);
        $this->actingAs($admin)->get('/admin/supplier-batches')->assertOk()->assertSee('Loturi de produse')->assertSee('V00339');
        $this->actingAs($this->staff(Role::Warehouse))->get('/admin/supplier-batches')->assertForbidden();

        $page = Livewire::actingAs($admin)->test(SupplierBatches::class)->assertSee('Verificare (nimic nu a fost scris)');
        $page->callAction('import')->assertSee('Rezultatul importului');
        $this->assertSame(79, Product::query()->where('import_batch', self::BATCH)->count());
        $page->callAction('rollback');
        $this->assertSame(0, Product::query()->count());
    }

    public function test_publish_makes_the_whole_batch_live_and_in_stock(): void
    {
        $this->batches()->import(self::BATCH);

        $this->assertSame(79, $this->batches()->publish(self::BATCH));

        $this->assertSame(79, Product::query()->published()->where('import_batch', self::BATCH)->where('stock_status', 'instock')->count());
        $this->get('/produs/solo-cognilio-iepure-hrana-umeda-conserva-x-100-g-v00339/')->assertOk()->assertSee('21,70');
        $again = $this->batches()->import(self::BATCH);
        $this->assertSame(['total' => 79, 'publicat' => 79], $again['counts']);
        $this->assertSame(0, $this->batches()->publish(self::BATCH));
    }
}
