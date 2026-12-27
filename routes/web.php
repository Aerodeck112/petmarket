<?php

use App\Http\Controllers\Site\PageController;
use App\Support\Vitim;
use Illuminate\Support\Facades\Route;

Route::get('/', [PageController::class, 'home'])->name('home');

require __DIR__.'/site.php';

// Panoul VITIM AI: adresa de comenzi semnate (/vitim/command) si /llms.txt (site-ul nu are unul propriu).
Vitim::routes();

// Ultima ruta: pagini si articole, cu slug-urile de prim nivel din WordPress.
Route::get('/{slug}', [PageController::class, 'show'])->where('slug', '(?!install$)[a-z0-9\-]+')->name('page');

// Adresele necunoscute trec si ele prin middleware-ul web, ca redirecturile 301 pe mai multe segmente sa functioneze.
Route::fallback(fn () => abort(404));
