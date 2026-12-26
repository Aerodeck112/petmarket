<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Filament\Pages\SupplierPriceLists;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\Product;
use App\Services\Pricing\BulkPricing;
use App\Services\Pricing\SupplierPriceList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class SupplierPriceListTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function listFile(array $rows): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pl').'.json';
        $this->files[] = $file;
        file_put_contents($file, json_encode(array_map(fn ($r) => $r + ['product_name' => 'Produs '.$r['supplier_sku'], 'packaging_source' => '', 'vat_pct_inferred' => 11, 'status' => 'CANDIDATE', 'hold_reasons' => [], 'notes' => [], 'source_row' => 1], $rows)));

        return $file;
    }

    private function make(string $name, string $sku, ?string $gtin, int $price, array $attrs = []): Product
    {
        return Product::query()->create($attrs + ['name' => $name, 'slug' => str($name)->slug(), 'sku' => $sku, 'gtin' => $gtin, 'status' => 'published',
            'regular_price' => $price, 'description' => '<p>Descriere</p>', 'vat_rate' => 11, 'manage_stock' => true, 'stock_qty' => 7]);
    }

    private function plan(array $rows, array $options = []): array
    {
        return app(SupplierPriceList::class)->plan($this->listFile($rows), $options, 'lista.json');
    }

    private function statusOf(array $plan, string $sku): string
    {
        return collect($plan['rows'])->firstWhere('sku', $sku)['status'];
    }

    public function test_price_rule_is_list_price_plus_markup_rounded_down_and_capped_at_15_percent(): void
    {
        $this->make('Taste of the Wild 12,2 kg', '9761', '074198614394', 29093);
        $this->make('Taste of the Wild 2 kg', '9054', '0074198614387', 6935);
        $this->make('Signature7 Ton', '19504', '0753692084680', 591);
        $rows = [
            ['supplier_sku' => '9761', 'ean' => '074198614394', 'list_price_gross_ron' => '290.93'],
            ['supplier_sku' => '9054', 'ean' => '074198614387', 'list_price_gross_ron' => '63.05'],
            ['supplier_sku' => '19504', 'ean' => '0753692084680', 'list_price_gross_ron' => '5.38'],
        ];
        $new = fn (array $plan) => collect($plan['rows'])->pluck('new', 'sku')->all();

        $this->assertSame(['9761' => 33456, '9054' => 7250, '19504' => 618], $new($this->plan($rows)));
        $this->assertSame(15, $this->plan($rows, ['markup' => 40])['options']['markup']);
        $this->assertSame(['9761' => 29093, '9054' => 6305, '19504' => 538], $new($this->plan($rows, ['markup' => 0])));
    }

    public function test_only_exact_code_and_ean_matches_are_updated_everything_else_goes_to_review(): void
    {
        $this->make('Exact', 'A1', '4006381333931', 1000);
        $this->make('Doar cod', 'B1', null, 1000);
        $this->make('Cod A', 'C1', '4006381333948', 1000);
        $this->make('EAN B', 'C2', '4006381333955', 1000);
        $this->make('Reteta', 'D1', '4006381333962', 1000, ['sale_restriction' => 'rx']);
        $this->make('Bax', 'E1', '4006381333979', 1000);
        $this->make('TVA implicit', 'F1', '4006381333986', 1000, ['vat_rate' => null]);
        $plan = $this->plan([
            ['supplier_sku' => 'A1', 'ean' => '4006381333931', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'B1', 'ean' => '4006381333924', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'C1', 'ean' => '4006381333955', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'D1', 'ean' => '4006381333962', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'E1', 'ean' => '4006381333979', 'list_price_gross_ron' => '60.00'],
            ['supplier_sku' => 'F1', 'ean' => '4006381333986', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'Z9', 'ean' => '4006381333993', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'H1', 'ean' => '123', 'list_price_gross_ron' => '10.00', 'status' => 'REVIEW', 'hold_reasons' => ['EAN_INVALID_OR_MISSING']],
        ]);

        $this->assertSame('actualizare', $this->statusOf($plan, 'A1'));
        $this->assertSame('o_cheie', $this->statusOf($plan, 'B1'));
        $this->assertSame('conflict', $this->statusOf($plan, 'C1'));
        $this->assertSame('regim', $this->statusOf($plan, 'D1'));
        $this->assertSame('peste30', $this->statusOf($plan, 'E1'));
        $this->assertSame('tva', $this->statusOf($plan, 'F1'));
        $this->assertSame('negasit', $this->statusOf($plan, 'Z9'));
        $this->assertSame('blocat_lista', $this->statusOf($plan, 'H1'));

        $withVat = $this->plan([['supplier_sku' => 'F1', 'ean' => '4006381333986', 'list_price_gross_ron' => '10.00']], ['fix_vat' => true]);
        $this->assertSame('actualizare', $this->statusOf($withVat, 'F1'));
        $this->assertSame(11, $withVat['rows'][0]['set_vat']);
    }

    public function test_apply_changes_only_the_price_is_conditional_idempotent_and_revertible(): void
    {
        $food = Category::query()->create(['name' => 'Hrana', 'slug' => 'hrana']);
        $a = $this->make('Hrana A', 'A1', '4006381333931', 1000, ['vat_rate' => null, 'sale_price' => 900]);
        $a->categories()->attach($food->id);
        $b = $this->make('Hrana B', 'B1', '4006381333948', 2000);
        $rows = [
            ['supplier_sku' => 'A1', 'ean' => '4006381333931', 'list_price_gross_ron' => '10.00'],
            ['supplier_sku' => 'B1', 'ean' => '4006381333948', 'list_price_gross_ron' => '20.00'],
        ];
        $before = $a->fresh()->only(['name', 'slug', 'sku', 'gtin', 'description', 'status', 'stock_qty', 'stock_status', 'sale_price']);
        $plan = $this->plan($rows, ['fix_vat' => true]);
        $b->update(['regular_price' => 2100]); // schimbat intre previzualizare si aplicare

        $r = app(SupplierPriceList::class)->apply($plan);

        $this->assertSame(1, $r['updated']);
        $this->assertSame(1, $r['skipped']);
        $this->assertSame(1150, $a->fresh()->regular_price);
        $this->assertSame(11.0, $a->fresh()->vat_rate);
        $this->assertSame($before, $a->fresh()->only(array_keys($before)));
        $this->assertSame([$food->id], $a->fresh()->categories->pluck('id')->all());
        $this->assertSame(2100, $b->fresh()->regular_price);

        // Reluarea: acelasi pret, nimic de aplicat, fara +15% cumulat.
        $again = $this->plan($rows, ['fix_vat' => true]);
        $this->assertSame('neschimbat', $this->statusOf($again, 'A1'));
        $this->assertSame('actualizare', $this->statusOf($again, 'B1')); // sarit data trecuta, acum se aplica
        $this->assertSame(1, app(SupplierPriceList::class)->apply($again)['updated']);
        $third = $this->plan($rows, ['fix_vat' => true]);
        $this->assertSame(['total' => 2, 'neschimbat' => 2], $third['counts']);
        $this->assertSame(0, app(SupplierPriceList::class)->apply($third)['updated']);
        $this->assertSame([1150, 2300], [$a->fresh()->regular_price, $b->fresh()->regular_price]);

        app(BulkPricing::class)->revert(PriceChange::query()->orderBy('id')->firstOrFail());
        $this->assertSame(1000, $a->fresh()->regular_price);
        $this->assertNull($a->fresh()->vat_rate);
    }

    public function test_raw_supplier_excel_is_read_with_header_detection(): void
    {
        $this->make('Hrana X', '01592', '9001613015536', 1000);
        $file = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        $this->files[] = $file;
        $rows = [
            ['OFERTA PAMAS TRADING'],
            ['Cod', 'Cod EAN', 'Denumire produs', 'Ambalaj', 'Pret / BUC fara TVA', 'Pret / BUC cu TVA inclus', 'Pret intalnit pe piata cu TVA'],
            ['RUPP - RECOMPENSE PISICI'],
            ['01592', '9001613015536', 'Rupp Batoane 6 buc', 'cutie', '9.009', '10.00', '15'],
        ];
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE);
        $xml = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $i => $cells) {
            $xml .= '<row r="'.($i + 1).'">';
            foreach ($cells as $j => $v) {
                $ref = chr(65 + $j).($i + 1);
                $xml .= is_numeric($v) && ! str_starts_with($v, '0') ? '<c r="'.$ref.'"><v>'.$v.'</v></c>' : '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($v).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $zip->close();

        $plan = app(SupplierPriceList::class)->plan($file, [], 'oferta.xlsx');

        $this->assertSame(1, $plan['counts']['total']);
        $row = $plan['rows'][0];
        $this->assertSame(['01592', 1000, 11, 1150, 'actualizare'], [$row['sku'], $row['list_gross'], $row['vat'], $row['new'], $row['status']]);
    }

    public function test_admin_page_previews_and_applies(): void
    {
        $this->seedShop();
        $p = $this->make('Hrana A', 'A1', '4006381333931', 1000);
        $file = $this->listFile([['supplier_sku' => 'A1', 'ean' => '4006381333931', 'list_price_gross_ron' => '10.00']]);
        $admin = $this->staff(Role::Admin);
        $this->actingAs($admin)->get('/admin/supplier-price-lists')->assertOk()->assertSee('Prețuri din lista furnizorului');
        $this->actingAs($this->staff(Role::Warehouse))->get('/admin/supplier-price-lists')->assertForbidden();

        $plan = app(SupplierPriceList::class)->plan($file, [], 'lista.json');
        $page = Livewire::actingAs($admin)->test(SupplierPriceLists::class)->set('token', $plan['token'])->assertSee('Se actualizează (1)')->assertSee('11,50 lei');
        $page->callAction('apply');
        $this->assertSame(1150, $p->fresh()->regular_price);
        $this->assertSame(1, PriceChange::query()->count());
    }
}
