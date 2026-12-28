<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Valheim\ModsController;
use Valheim\OverviewController;
use Valheim\PlanController;
use Valheim\PlayersController;
use Valheim\SettingsController;
use Valheim\WorldsController;

// /api/client/servers/{server}/extensions/valheim. The panel lets every person of a server through: each action checks its own rights.
Route::get('/here', [OverviewController::class, 'here']);
Route::get('/overview', [OverviewController::class, 'overview'])->middleware('throttle:60,1,valheim-overview');
Route::get('/now', [OverviewController::class, 'now']);
Route::get('/settings', [SettingsController::class, 'index']);
Route::get('/players', [PlayersController::class, 'index'])->middleware('throttle:60,1,valheim-people');
Route::get('/worlds', [WorldsController::class, 'index'])->middleware('throttle:40,1,valheim-list');
Route::get('/worlds/link', [WorldsController::class, 'link'])->middleware('throttle:20,1,valheim-link');
Route::get('/mods', [ModsController::class, 'index']);
Route::get('/mods/config', [ModsController::class, 'config']);
Route::get('/plan', [PlanController::class, 'index']);
Route::middleware('throttle:40,1,valheim-store')->group(function (): void {
    Route::get('/store', [ModsController::class, 'search']);
    Route::get('/store/plan', [ModsController::class, 'plan']);
    Route::get('/store/news', [ModsController::class, 'news']);
});

// The panel counts a limit without a name of its own for all extensions together: used up here, it would shut the pages of others. So each kind has its own.
Route::middleware('throttle:30,1,valheim-server')->group(function (): void {
    Route::post('/restart', [OverviewController::class, 'restart']);
    Route::put('/plan/restart', [PlanController::class, 'restart']);
});
Route::middleware('throttle:30,1,valheim-settings')->group(function (): void {
    Route::post('/settings', [SettingsController::class, 'save']);
    Route::post('/settings/back', [SettingsController::class, 'back']);
});
Route::middleware('throttle:30,1,valheim-players')->group(function (): void {
    Route::post('/players', [PlayersController::class, 'act']);
    Route::post('/players/undo', [PlayersController::class, 'undo']);
    Route::put('/players/keep', [PlayersController::class, 'keep']);
    Route::post('/players/forget', [PlayersController::class, 'forget']);
});
Route::middleware('throttle:30,1,valheim-worlds')->group(function (): void {
    Route::post('/worlds/copy', [WorldsController::class, 'copy']);
    Route::post('/worlds/bring', [WorldsController::class, 'bring']);
    Route::post('/worlds/rename', [WorldsController::class, 'rename']);
    Route::post('/worlds/choose', [WorldsController::class, 'choose']);
    Route::post('/worlds/fresh', [WorldsController::class, 'fresh']);
    Route::post('/worlds/drop', [WorldsController::class, 'drop']);
    Route::post('/worlds/upload', [WorldsController::class, 'upload']);
    Route::post('/worlds/forget', [WorldsController::class, 'forget']);
});
Route::middleware('throttle:30,1,valheim-mods')->group(function (): void {
    Route::put('/mods', [ModsController::class, 'turn']);
    Route::post('/mods/install', [ModsController::class, 'install']);
    Route::post('/mods/upload', [ModsController::class, 'upload']);
    Route::post('/mods/take', [ModsController::class, 'take']);
    Route::post('/mods/drop', [ModsController::class, 'drop']);
    Route::post('/mods/gone', [ModsController::class, 'gone']);
    Route::post('/mods/config', [ModsController::class, 'write']);
});
