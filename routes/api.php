<?php

use App\Http\Controllers\ArtistEnrichmentApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('artists', [ArtistEnrichmentApiController::class, 'index']);
    Route::get('artists/{id}', [ArtistEnrichmentApiController::class, 'show'])->where('id', '[0-9]+');
});
