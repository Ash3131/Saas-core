<?php
use Illuminate\Http\Request;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\ActivityLogController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\CompanyController;
use App\Http\Controllers\API\PasswordResetController;

// Public auth routes (throttled to slow down brute force and spam)
Route::middleware('throttle:10,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware('throttle:5,1')->group(function () {
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink']);
    Route::post('/reset-password', [PasswordResetController::class, 'reset']);
});

Route::middleware('auth:sanctum')->group(function () {

    // Auth
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Cache Metrics
    Route::get('/cache-metrics', [UserController::class, 'cacheMetrics']);
    
    // Notifications
    Route::get('/notifications', [UserController::class, 'notifications']);
    Route::post('/notifications-read-all', [UserController::class, 'markAsReadAll']);

    // Dashboard
    Route::get('/dashboard/signups', [DashboardController::class, 'signups'])
        ->middleware('permission:view_users');
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])
        ->middleware('permission:view_activity_logs');

    // Companies (super admin only)
    Route::get('/companies', [CompanyController::class, 'index']);

    // Users
    Route::prefix('users')->group(function () {

        Route::middleware('permission:view_users')->group(function () {
            Route::get('/', [UserController::class, 'index']);
            Route::get('/{id}', [UserController::class, 'show']);
        });

        Route::middleware('permission:update_users')->group(function () {
            Route::put('/{id}', [UserController::class, 'update']);
        });

        Route::middleware('permission:create_users')->group(function () {
            Route::post('/store', [UserController::class, 'store']);
        });

        Route::middleware('permission:delete_users')->group(function () {
            Route::delete('/{id}', [UserController::class, 'destroy']);
        });

    });

});