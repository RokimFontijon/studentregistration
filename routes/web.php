<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\RegistrarController;
use App\Http\Controllers\StudentController;
use App\Http\Middleware\ApiRateLimit;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;

Route::middleware(SecurityHeaders::class)->group(function () {
    // The single-page frontend.
    Route::view('/', 'app');

    Route::prefix('api')->group(function () {
        // Public
        Route::get('/health', [PublicController::class, 'health']);
        Route::get('/config', [PublicController::class, 'config']);
        Route::get('/track/{ref}', [PublicController::class, 'track'])
            ->middleware(ApiRateLimit::class . ':track,30,60');

        // Auth
        Route::post('/auth/register', [AuthController::class, 'register'])->middleware(ApiRateLimit::class . ':auth,10,60');
        Route::post('/auth/login', [AuthController::class, 'login'])->middleware(ApiRateLimit::class . ':auth,10,60');
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);

        // Student
        Route::middleware(EnsureRole::class . ':student')->prefix('my')->group(function () {
            Route::get('/application', [StudentController::class, 'application']);
            Route::post('/notices/read', [StudentController::class, 'readNotices']);
            Route::post('/other-documents', [StudentController::class, 'storeOther']);
            Route::post('/documents/{type}', [StudentController::class, 'upload']);
            Route::delete('/documents/{type}', [StudentController::class, 'destroy']);
            Route::get('/documents/{type}/file', [StudentController::class, 'myFile']);
        });

        // Registrar
        Route::middleware(EnsureRole::class . ':registrar')->prefix('registrar')->group(function () {
            Route::get('/summary', [RegistrarController::class, 'summary']);
            Route::get('/queue', [RegistrarController::class, 'queue']);
            Route::get('/applicants', [RegistrarController::class, 'applicants']);
            Route::get('/applicants/{id}', [RegistrarController::class, 'showApplicant'])->whereNumber('id');
            Route::get('/documents/{id}/file', [RegistrarController::class, 'documentFile'])->whereNumber('id');
            Route::post('/documents/{id}/verify', [RegistrarController::class, 'verify'])->whereNumber('id');
            Route::post('/documents/{id}/return', [RegistrarController::class, 'returnDocument'])->whereNumber('id');
            Route::post('/applicants/{id}/remind', [RegistrarController::class, 'remind'])->whereNumber('id');
            Route::get('/requests', [RegistrarController::class, 'requests']);
            Route::post('/requests', [RegistrarController::class, 'storeRequest']);
            Route::delete('/requests/{id}', [RegistrarController::class, 'cancelRequest'])->whereNumber('id');
            Route::get('/audit', [RegistrarController::class, 'audit']);
            Route::put('/settings', [RegistrarController::class, 'updateSettings']);
        });

        // Anything else under /api
        Route::any('/{any}', fn () => response()->json(['error' => 'Not found.'], 404))->where('any', '.*');
    });
});
