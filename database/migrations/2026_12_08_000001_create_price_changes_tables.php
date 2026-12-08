<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Istoricul modificarilor de pret in bloc (Gestiune prețuri), cu preturile vechi, ca sa poata fi anulate. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('description', 255);
            $t->json('params');
            $t->unsignedInteger('products_count')->default(0);
            $t->timestamp('reverted_at')->nullable();
            $t->unsignedInteger('reverted_skipped')->default(0);
            $t->timestamps();
        });

        Schema::create('price_change_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('price_change_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $t->unsignedInteger('old_regular')->nullable();
            $t->unsignedInteger('old_sale')->nullable();
            $t->timestamp('old_sale_starts_at')->nullable();
            $t->timestamp('old_sale_ends_at')->nullable();
            $t->unsignedInteger('new_regular')->nullable();
            $t->unsignedInteger('new_sale')->nullable();
            $t->timestamp('new_sale_starts_at')->nullable();
            $t->timestamp('new_sale_ends_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_change_items');
        Schema::dropIfExists('price_changes');
    }
};
