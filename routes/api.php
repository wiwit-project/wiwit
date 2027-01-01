<?php

use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\InstanceController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\TransactionExportController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/instance', InstanceController::class)->name('instance');

    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware(['throttle:login', 'json.body'])
        ->name('auth.login');

    Route::get('/transactions/exports/{export}/file', [TransactionExportController::class, 'file'])
        ->middleware('signed')
        ->name('transactions.exports.file');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::get('/transactions', [TransactionController::class, 'index'])->middleware('abilities:view')->name('transactions.index');
        Route::post('/transactions', [TransactionController::class, 'store'])->middleware(['abilities:create', 'json.body'])->name('transactions.store');
        Route::post('/transactions/exports', [TransactionExportController::class, 'store'])
            ->middleware(['abilities:view', 'throttle:exports', 'json.body'])
            ->name('transactions.exports.store');
        Route::get('/transactions/exports/{export}', [TransactionExportController::class, 'show'])->middleware('abilities:view')->name('transactions.exports.show');
        Route::get('/transactions/exports/{export}/download', [TransactionExportController::class, 'download'])->middleware('abilities:view')->name('transactions.exports.download');
        Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->middleware('abilities:view')->name('transactions.show');
        Route::patch('/transactions/{transaction}', [TransactionController::class, 'update'])->middleware(['abilities:update', 'json.body'])->name('transactions.update');
        Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->middleware('abilities:delete')->name('transactions.destroy');

        Route::get('/analytics/series', [AnalyticsController::class, 'series'])->middleware('abilities:view')->name('analytics.series');
        Route::get('/analytics/categories', [AnalyticsController::class, 'categories'])->middleware('abilities:view')->name('analytics.categories');
        Route::get('/analytics/overview', [AnalyticsController::class, 'overview'])->middleware('abilities:view')->name('analytics.overview');

        Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');

        Route::get('/tags', [TagController::class, 'index'])->middleware('abilities:view')->name('tags.index');
        Route::post('/tags', [TagController::class, 'store'])->middleware(['abilities:create', 'json.body'])->name('tags.store');
        Route::get('/tags/{tag}', [TagController::class, 'show'])->middleware('abilities:view')->name('tags.show');
        Route::patch('/tags/{tag}', [TagController::class, 'update'])->middleware(['abilities:update', 'json.body'])->name('tags.update');
        Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->middleware('abilities:delete')->name('tags.destroy');

        Route::get('/categories', [CategoryController::class, 'index'])->middleware('abilities:view')->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->middleware(['abilities:create', 'json.body'])->name('categories.store');
        Route::get('/categories/{category}', [CategoryController::class, 'show'])->middleware('abilities:view')->name('categories.show');
        Route::patch('/categories/{category}', [CategoryController::class, 'update'])->middleware(['abilities:update', 'json.body'])->name('categories.update');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->middleware('abilities:delete')->name('categories.destroy');
    });
});
