<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Actualizarile din listele furnizorilor pot corecta si cota de TVA; anularea o pune la loc. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('price_change_items', 'old_vat_rate')) {
            Schema::table('price_change_items', function (Blueprint $t) {
                $t->decimal('old_vat_rate', 5, 2)->nullable();
                $t->decimal('new_vat_rate', 5, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('price_change_items', fn (Blueprint $t) => $t->dropColumn(['old_vat_rate', 'new_vat_rate']));
    }
};
