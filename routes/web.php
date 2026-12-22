<?php

use App\Http\Controllers\Api\Admin\ClinicController;
use App\Http\Controllers\Api\Admin\ReportController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\Staff\QueueController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- Halaman
Route::view('/', 'pages.jadwal');
Route::view('/layar', 'pages.layar');
Route::view('/privasi', 'pages.privasi');
Route::get('/masuk', [PageController::class, 'auth'])->defaults('tab', 'masuk');
Route::get('/daftar', [PageController::class, 'auth'])->defaults('tab', 'daftar');
Route::view('/ganti-sandi', 'pages.ganti-sandi')->middleware('role:any');

Route::middleware('role:patient')->group(function () {
    Route::get('/ambil', [PageController::class, 'booking']);
    Route::get('/tiket/{id?}', [PageController::class, 'ticket'])->where('id', '[0-9A-Za-z]{26}');
    Route::view('/notifikasi', 'pages.notifikasi');
});
Route::view('/petugas', 'pages.petugas')->middleware('role:staff');
Route::middleware('role:admin')->prefix('admin')->group(function () {
    Route::view('/', 'pages.admin.ringkasan');
    Route::view('/laporan', 'pages.admin.laporan');
    Route::view('/poli', 'pages.admin.poli');
    Route::view('/penutupan', 'pages.admin.penutupan');
    Route::view('/akun', 'pages.admin.akun');
});

// ---------------------------------------------------------------- API v1 (sesi cookie dan CSRF)
Route::prefix('api/v1')->group(function () {
    Route::get('clinics', [PublicController::class, 'clinics']);
    Route::get('display', [PublicController::class, 'display']);

    // Awalan memisahkan penghitung tiap rute; tanpa itu login dari satu jaringan ikut menghabiskan jatah pendaftaran.
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1,daftar');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:30,1,masuk');
    Route::middleware('role:any')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1,sandi');
    });

    Route::middleware('role:patient')->group(function () {
        Route::post('tickets', [TicketController::class, 'store'])->middleware('throttle:20,1,tiket');
        Route::get('tickets', [TicketController::class, 'index']);
        Route::get('tickets/{id}', [TicketController::class, 'show']);
        Route::get('tickets/{id}/status', [TicketController::class, 'show']);
        Route::get('tickets/{id}/qr.svg', [TicketController::class, 'qr']);
        Route::post('tickets/{id}/cancel', [TicketController::class, 'cancel']);
        Route::get('notifications', [TicketController::class, 'notifications']);
        Route::patch('notifications/{id}', [TicketController::class, 'readNotification'])->whereNumber('id');
    });

    Route::middleware('role:staff')->prefix('staff')->group(function () {
        Route::whereNumber('clinic')->group(function () {
            Route::get('clinics/{clinic}/queue', [QueueController::class, 'queue']);
            Route::post('clinics/{clinic}/walk-ins', [QueueController::class, 'walkIn']);
            Route::post('clinics/{clinic}/check-ins', [QueueController::class, 'checkIn']);
            Route::post('clinics/{clinic}/call-next', [QueueController::class, 'callNext']);
            Route::post('clinics/{clinic}/{action}', [QueueController::class, 'dayAction'])->whereIn('action', ['pause', 'resume', 'close-day']);
        });
        Route::post('tickets/{id}/{action}', [QueueController::class, 'ticketAction'])
            ->whereIn('action', ['priority', 'recall', 'skip', 'start', 'complete', 'requeue']);
    });

    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('dashboard', [ReportController::class, 'dashboard']);
        Route::get('reports', [ReportController::class, 'index']);
        Route::get('reports/export', [ReportController::class, 'export']);

        Route::get('clinics', [ClinicController::class, 'index']);
        Route::post('clinics', [ClinicController::class, 'store']);
        Route::put('clinics/{clinic}', [ClinicController::class, 'update']);
        Route::delete('clinics/{clinic}', [ClinicController::class, 'destroy']);
        Route::post('clinics/{clinic}/restore', [ClinicController::class, 'restore']);

        Route::get('closures', [ClinicController::class, 'closures']);
        Route::get('closures/impact', [ClinicController::class, 'closureImpact']);
        Route::post('closures', [ClinicController::class, 'storeClosure']);
        Route::delete('closures/{closure}', [ClinicController::class, 'destroyClosure']);

        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword']);
        Route::post('users/{user}/{action}', [UserController::class, 'setStatus'])->whereIn('action', ['disable', 'enable']);
    });
});
