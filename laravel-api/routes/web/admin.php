<?php

use App\Http\Controllers\AdminVideoController;
use App\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->controller(PageController::class)
    ->group(function () {
        Route::get('/', 'admin')->name('dashboard');
        Route::get('/users', 'adminUsers')->name('users');
        Route::get('/tenants', 'adminTenants')->name('tenants');
        Route::get('/plans', 'adminPlans')->name('plans');
    });

// A web route, not an API one: the browser reaches it by navigating, so the session
// cookie authenticates it.
Route::middleware(['auth', 'admin'])
    ->get('/admin/videos/{id}/download/file', [AdminVideoController::class, 'downloadFile'])
    ->name('admin.videos.download');
