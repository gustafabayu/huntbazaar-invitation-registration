<?php

use App\Http\Controllers\Admin\InvitationController;
use App\Http\Controllers\Admin\LoginController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1')->name('login.submit');
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    Route::get('/dashboard', function () {
        return view('admin.dashboard');
    })->middleware('admin')->name('dashboard');

    Route::get('/invitations/{invitation}', [InvitationController::class, 'show'])
        ->middleware('admin')
        ->name('invitations.show');

    Route::post('/invitations', [InvitationController::class, 'store'])
        ->middleware(['admin', 'throttle:20,1'])
        ->name('invitations.store');
});
