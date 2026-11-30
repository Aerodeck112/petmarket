<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Actualizarea 0.1.4: magazinul nu mai apare ca „by HiKeVet”. Se curăță și textele deja salvate pe site
 * (setări, bannere, pagini, articole), doar acolo unde apar formulările vechi; restul textelor rămân neschimbate.
 */
return new class extends Migration
{
    private const PHRASES = [
        'Pet Market by HiKeVet' => 'Pet Market',
        ' by HiKeVet' => '',
        'by HiKeVet' => '',
        'alese de medicii HiKeVet' => 'pentru câini și pisici',
        'aleasă de medicii HiKeVet' => 'aleasă cu grijă',
        'de la medicii HiKeVet' => 'pentru câini și pisici',
        'medicii HiKeVet' => 'echipa Pet Market',
        'clinicii HiKeVet' => 'Pet Market',
    ];

    public function up(): void
    {
        $fix = fn (?string $text) => $text === null ? null : trim(strtr($text, self::PHRASES));

        if (Schema::hasTable('settings')) {
            foreach (DB::table('settings')->where('is_encrypted', false)->where('value', 'like', '%HiKeVet%')->get() as $row) {
                // Valoarea se păstrează ca {"v": "..."} (vezi App\Support\Settings::set).
                $value = json_decode((string) $row->value, true);
                if (is_array($value) && is_string($value['v'] ?? null)) {
                    $value['v'] = $row->key === 'shop.byline' ? '' : $fix($value['v']);
                    DB::table('settings')->where('id', $row->id)->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
                }
            }
        }
        foreach (['banners' => ['title', 'subtitle'], 'pages' => ['lead', 'seo_title', 'seo_description'], 'posts' => ['author_name']] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                foreach (DB::table($table)->where($column, 'like', '%HiKeVet%')->get(['id', $column]) as $row) {
                    $new = $column === 'author_name' ? 'Pet Market' : $fix($row->{$column});
                    DB::table($table)->where('id', $row->id)->update([$column => $new]);
                }
            }
        }
        Cache::forget('settings.all');
    }

    public function down(): void {}

};
