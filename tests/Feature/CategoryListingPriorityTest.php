<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryListingPriorityTest extends TestCase
{
    use RefreshDatabase;

    public function test_clinic_equipment_comes_first_in_the_veterinary_equipment_category(): void
    {
        $root = Category::query()->create(['name' => 'Echipamente veterinare', 'slug' => 'echipamente-veterinare']);
        $dental = Category::query()->create(['name' => 'Stomatologie', 'slug' => 'stomatologie', 'parent_id' => $root->id, 'listing_priority' => 10]);
        $consumables = Category::query()->create(['name' => 'Consumabile', 'slug' => 'consumabile', 'parent_id' => $root->id]);
        $make = function (string $name, int $price, Category $cat, string $published) {
            $p = Product::query()->create(['name' => $name, 'slug' => str($name)->slug(), 'status' => 'published', 'regular_price' => $price, 'published_at' => $published]);
            $p->categories()->attach($cat->id);
        };
        $make('Manusi nitril', 3000, $consumables, '2026-12-10');
        $make('Comprese sterile', 2000, $consumables, '2026-12-11');
        $make('Detartraj cu ultrasunete', 597300, $dental, '2026-01-01');
        $make('Unitate dentara', 1358500, $dental, '2026-01-02');

        $html = $this->get('/categorie-produs/echipamente-veterinare/')->assertOk()->getContent();
        $pos = fn (string $s) => strpos($html, $s);
        $this->assertTrue($pos('Unitate dentara') < $pos('Detartraj cu ultrasunete'));
        $this->assertTrue($pos('Detartraj cu ultrasunete') < $pos('Comprese sterile'));
        $this->assertTrue($pos('Comprese sterile') < $pos('Manusi nitril'));

        // Fara subcategorii prioritare, ordinea ramane cea obisnuita (cele mai noi primele).
        $dental->update(['listing_priority' => 0]);
        $html = $this->get('/categorie-produs/echipamente-veterinare/')->getContent();
        $this->assertTrue(strpos($html, 'Comprese sterile') < strpos($html, 'Unitate dentara'));
    }
}
