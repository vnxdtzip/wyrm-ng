<?php

use Illuminate\Support\Facades\Route;

// Public site + self-service client portal (Vue SPA in resources/js/client.js).
// Client-side routing handles the sub-paths; data comes from /api/v1/client with
// the UUID bearer token.
Route::view('/', 'app')->name('home');
Route::view('/terms', 'app');
Route::view('/privacy', 'app');
Route::view('/app/{path?}', 'app')->where('path', '.*')->name('app');

// Admin panel (separate Vue SPA in resources/js/app.js). Data comes from
// /api/v1/admin with the session cookie.
Route::view('/admin/{path?}', 'admin')->where('path', '.*')->name('admin');
