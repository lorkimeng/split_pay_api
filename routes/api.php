<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\GroupController;
use App\Http\Controllers\API\WalletController;
use App\Http\Controllers\API\ExpenseController;
use App\Http\Controllers\API\SettlementController;
use App\Http\Controllers\API\ReportController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\ProfileController;

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::get('/profile', [AuthController::class, 'profile']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });

    // Profile endpoint
    Route::prefix('profile')->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::put('/', [ProfileController::class, 'update']);
        Route::put('/password', [ProfileController::class, 'updatePassword']);
    });

    // Dashboard endpoint
    Route::get('dashboard', [DashboardController::class, 'index']);

    // User management
    Route::apiResource('users', UserController::class);

    // Group management
    Route::apiResource('groups', GroupController::class);

    // Wallet management
    Route::apiResource('wallets', WalletController::class);
    Route::post('wallets/{id}/deposits', [WalletController::class, 'addDeposit']);
    Route::put('wallets/{id}/deposits/{depositId}', [WalletController::class, 'updateDeposit']);
    Route::delete('wallets/{id}/deposits/{depositId}', [WalletController::class, 'destroyDeposit']);

    // Expense management
    Route::apiResource('expenses', ExpenseController::class);
    Route::put('expenses/{id}/settle', [ExpenseController::class, 'settleExpense']);

    // Settlement management
    Route::apiResource('settlements', SettlementController::class);

    // Report management
    Route::get('reports/summary', [ReportController::class, 'summary']);
    Route::get('reports/detail', [ReportController::class, 'detail']);
});
