<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OffsiteBackups\Http\Controllers\ClientArchiveController;

Route::get('/archives', [ClientArchiveController::class, 'index']);
Route::post('/archives/{uuid}', [ClientArchiveController::class, 'store'])->whereUuid('uuid')->middleware('throttle:10,1');
Route::post('/archives/{uuid}/recover', [ClientArchiveController::class, 'recover'])->whereUuid('uuid')->middleware('throttle:10,1');
Route::delete('/archives/{uuid}', [ClientArchiveController::class, 'destroy'])->whereUuid('uuid');
