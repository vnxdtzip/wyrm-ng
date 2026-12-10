<?php

use App\Http\Controllers\Api\Admin\AuthController;
use App\Http\Controllers\Api\Admin\ClientController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\DeviceActionController;
use App\Http\Controllers\Api\Admin\DeviceController;
use App\Http\Controllers\Api\Admin\DeviceHistoryController;
use App\Http\Controllers\Api\Admin\LiveActivityController;
use App\Http\Controllers\Api\Admin\ProxyAccountActionController;
use App\Http\Controllers\Api\Admin\ProxyAccountController;
use App\Http\Controllers\Api\Admin\ProxyAccountHistoryController;
use App\Http\Controllers\Api\Admin\ProxyRequestController;
use App\Http\Controllers\Api\Admin\ProxySessionController;
use App\Http\Controllers\Api\Admin\ProxySettingsController;
use App\Http\Controllers\Api\Admin\TrafficUsageController;
use App\Http\Controllers\Api\Client\PortalController as ClientPortalController;
use App\Http\Controllers\Api\Client\RegistrationController as ClientRegistrationController;
use App\Http\Controllers\Api\Device\EnrollmentController;
use App\Http\Controllers\Api\Device\HeartbeatController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {

    /*
    | Agent API (ESP32) — docs/DEVICE-API.md
    */
    Route::prefix('device')->group(function (): void {
        Route::post('enroll', EnrollmentController::class)
            ->middleware('throttle:device-enroll');

        Route::post('heartbeat', HeartbeatController::class)
            ->middleware(['throttle:device-heartbeat', 'device.auth']);
    });

    /*
    | Admin API (panel)
    */
    Route::prefix('admin')->group(function (): void {
        Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:admin-login');
        Route::post('auth/session', [AuthController::class, 'sessionLogin'])->middleware('throttle:admin-login');

        Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
            Route::post('auth/logout', [AuthController::class, 'logout']);
            Route::get('auth/me', [AuthController::class, 'me']);

            // Read access: every role (VIEWER, OPERATOR, ADMIN)
            Route::get('dashboard', DashboardController::class);
            Route::get('devices', [DeviceController::class, 'index']);
            Route::get('devices/{device}', [DeviceController::class, 'show']);
            Route::get('devices/{device}/ip-history', [DeviceHistoryController::class, 'ipHistory']);
            Route::get('devices/{device}/events', [DeviceHistoryController::class, 'events']);

            Route::get('clients', [ClientController::class, 'index']);
            Route::get('clients/{client}', [ClientController::class, 'show']);
            Route::get('proxy/settings', [ProxySettingsController::class, 'settings']);
            Route::get('proxy/eligible-devices', [ProxySettingsController::class, 'eligibleDevices']);
            Route::get('proxy-accounts', [ProxyAccountController::class, 'index']);
            Route::get('proxy-accounts/{proxyAccount}', [ProxyAccountController::class, 'show']);
            Route::get('proxy-accounts/{proxyAccount}/sessions', [ProxyAccountHistoryController::class, 'sessions']);
            Route::get('proxy-accounts/{proxyAccount}/usage', [ProxyAccountHistoryController::class, 'usage']);
            Route::get('proxy-accounts/{proxyAccount}/audit', [ProxyAccountHistoryController::class, 'audit']);
            Route::get('proxy-sessions', [ProxySessionController::class, 'index']);
            Route::get('proxy-sessions/summary', [ProxySessionController::class, 'summary']);
            Route::get('activity/live', LiveActivityController::class);
            Route::get('proxy/usage', [TrafficUsageController::class, 'index']);

            // Write access: OPERATOR and ADMIN
            Route::middleware('role:ADMIN,OPERATOR')->group(function (): void {
                Route::patch('devices/{device}', [DeviceController::class, 'update']);
                Route::delete('devices/{device}', [DeviceController::class, 'destroy']);
                Route::post('devices/{device}/block', [DeviceActionController::class, 'block']);
                Route::post('devices/{device}/unblock', [DeviceActionController::class, 'unblock']);
                Route::post('devices/{device}/maintenance', [DeviceActionController::class, 'maintenance']);
                Route::post('devices/{device}/credentials/revoke', [DeviceActionController::class, 'revokeCredentials']);

                Route::post('clients', [ClientController::class, 'store']);
                Route::post('clients/provision', [ClientController::class, 'provision']);
                Route::patch('clients/{client}', [ClientController::class, 'update']);
                Route::delete('clients/{client}', [ClientController::class, 'destroy']);
                Route::post('proxy-requests/{proxyRequest}/deny', [ProxyRequestController::class, 'deny']);

                Route::post('proxy-accounts', [ProxyAccountController::class, 'store']);
                Route::patch('proxy-accounts/{proxyAccount}', [ProxyAccountController::class, 'update']);
                Route::delete('proxy-accounts/{proxyAccount}', [ProxyAccountController::class, 'destroy']);
                Route::controller(ProxyAccountActionController::class)->prefix('proxy-accounts/{proxyAccount}')->group(function (): void {
                    Route::post('suspend', 'suspend');
                    Route::post('reactivate', 'reactivate');
                    Route::post('revoke', 'revoke');
                    Route::post('credentials/rotate', 'rotateCredentials');
                    Route::post('sessions/terminate', 'terminateSessions');
                });
                Route::post('proxy-sessions/{proxySession}/terminate', [ProxyAccountActionController::class, 'terminateSession']);
            });
        });
    });

    /*
    | Client portal API (/app) — self-service clients, UUID bearer auth.
    | register/config are public; everything else is behind client.auth.
    */
    Route::prefix('client')->group(function (): void {
        Route::get('config', [ClientRegistrationController::class, 'config']);
        Route::post('register', [ClientRegistrationController::class, 'register'])->middleware('throttle:10,1');

        Route::middleware('client.auth')->group(function (): void {
            Route::get('me', [ClientPortalController::class, 'me']);
            Route::post('credentials', [ClientPortalController::class, 'rotateCredentials']);
            Route::get('sessions', [ClientPortalController::class, 'sessions']);
            Route::get('usage', [ClientPortalController::class, 'usage']);
            Route::post('proxy-request', [ClientPortalController::class, 'requestProxy'])->middleware('throttle:30,1');
        });
    });
});
