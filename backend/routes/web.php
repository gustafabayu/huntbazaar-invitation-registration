<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\InvitationController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\InvitationController as InviteeInvitationController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/'.config('huntbazaar.invitation.path').'/{token}', [InviteeInvitationController::class, 'show'])
    ->middleware(['throttle:60,1', 'invitation.token'])
    ->name('invitation.show');

Route::post('/'.config('huntbazaar.invitation.path').'/{token}', [InviteeInvitationController::class, 'store'])
    ->middleware(['throttle:60,1', 'invitation.token'])
    ->name('invitation.store');

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1')->name('login.submit');
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware('admin')
        ->name('dashboard');

    Route::get('/invitations', [InvitationController::class, 'index'])
        ->middleware(['admin', 'throttle:60,1'])
        ->name('invitations.index');

    Route::get('/invitations/{invitation}', [InvitationController::class, 'show'])
        ->middleware('admin')
        ->name('invitations.show');

    Route::post('/invitations', [InvitationController::class, 'store'])
        ->middleware(['admin', 'throttle:20,1'])
        ->name('invitations.store');
});
