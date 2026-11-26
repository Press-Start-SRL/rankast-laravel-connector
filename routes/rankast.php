<?php

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Rankast\Connector\Http\Controllers\ConnectorController;
use Rankast\Connector\Http\Controllers\PairController;
use Rankast\Connector\Http\Middleware\Authenticate;

/*
| Le rotte del connector. Il gruppo (prefisso, dominio, middleware) lo
| mette il service provider leggendo config/rankast.php.
|
| La classe del throttle si scrive per intero invece dell'alias "throttle":
| in un'applicazione dove quell'alias non è registrato, l'alias darebbe un
| errore e queste rotte resterebbero senza limite.
*/

Route::post('pair', PairController::class)
    ->middleware(ThrottleRequests::class.':30,1')
    ->name('rankast.pair');

Route::middleware(Authenticate::class)->group(function () {
    Route::get('diagnostics', [ConnectorController::class, 'diagnostics'])->name('rankast.diagnostics');
    Route::post('probe', [ConnectorController::class, 'probe'])->name('rankast.probe');

    Route::get('posts/by-ref/{ref}', [ConnectorController::class, 'byRef'])
        ->where('ref', '[A-Za-z0-9._-]+')
        ->name('rankast.posts.by-ref');
    Route::post('posts', [ConnectorController::class, 'upsert'])->name('rankast.posts.upsert');

    Route::get('categories', [ConnectorController::class, 'categories'])->name('rankast.categories');
    Route::post('categories', [ConnectorController::class, 'createCategory'])->name('rankast.categories.create');
    Route::get('authors', [ConnectorController::class, 'authors'])->name('rankast.authors');
    Route::get('recent', [ConnectorController::class, 'recent'])->name('rankast.recent');

    Route::post('disconnect', [ConnectorController::class, 'disconnect'])->name('rankast.disconnect');
});
