<?php

use App\Services\Import\ImageDownloader;
use App\Support\Vitim;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Un singur cron in cPanel, in fiecare minut: php artisan schedule:run (vezi INSTALL_CPANEL.md).
Schedule::command('petmarket:daily')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('petmarket:backup --label=zilnic --verify')->dailyAt('02:15')->withoutOverlapping();
Schedule::command('auth:clear-resets')->daily();
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => Cache::forever('petmarket.last_cron_run', now()->toIso8601String()))->everyMinute()->name('petmarket-heartbeat');
// Reducerile programate (cu data de inceput / sfarsit) isi actualizeaza pretul afisat si filtrele.
Schedule::command('petmarket:sync-sales')->everyFifteenMinutes()->withoutOverlapping();
// Ecolet: AWB-urile si statusurile coletelor (doar daca integrarea este configurata).
Schedule::command('petmarket:ecolet-sync')->everyTenMinutes()->withoutOverlapping();
// Panoul VITIM AI: semnalul orar (versiuni, spatiu liber). Fara cod de conectare nu trimite nimic.
Schedule::call(fn () => Vitim::heartbeat())->hourly()->name('vitim-semnal')->withoutOverlapping(5);
// Pozele produselor din loturile furnizorilor: pana la copiere se afiseaza de la adresa furnizorului; aici se copiaza
// pe server (WebP, cu miniatura). Fara imagini in asteptare nu face nimic.
Schedule::call(function () {
    $images = app(ImageDownloader::class);
    if ($images->pending(true) > 0) {
        $images->run(30, 100, true);
    }
})->everyMinute()->name('imagini-loturi')->withoutOverlapping(10);
