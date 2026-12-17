<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\Auth\OtpAuthController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\PublicController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PublicController::class, 'home'])->name('home');
Route::get('/listings', [PublicController::class, 'listings'])->name('listings');

Route::get('/register', [OtpAuthController::class, 'showRegister'])->name('register'); // also reachable when signed in (shows a notice)

Route::middleware('guest')->group(function () {
    Route::get('/login', [OtpAuthController::class, 'showLogin'])->name('login');
    Route::post('/login/send', [OtpAuthController::class, 'sendLoginCode'])->middleware('throttle:otp-send')->name('login.send');
    Route::get('/login/verify', [OtpAuthController::class, 'showLoginVerify'])->name('login.verify');
    Route::post('/login/verify', [OtpAuthController::class, 'verifyLogin'])->middleware('throttle:otp-verify')->name('login.verify.submit');
    Route::post('/login/resend', [OtpAuthController::class, 'resendLogin'])->middleware('throttle:otp-send')->name('login.resend');

    Route::post('/register', [OtpAuthController::class, 'register'])->middleware('throttle:otp-send')->name('register.submit');
    Route::get('/register/verify', [OtpAuthController::class, 'showRegisterVerify'])->name('register.verify');
    Route::post('/register/verify', [OtpAuthController::class, 'verifyRegister'])->middleware('throttle:otp-verify')->name('register.verify.submit');
    Route::post('/register/resend', [OtpAuthController::class, 'resendRegister'])->middleware('throttle:otp-send')->name('register.resend');
});
Route::post('/logout', [OtpAuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::post('/switch-role/{role}', \App\Http\Controllers\RoleSwitchController::class)->name('role.switch');

    // secure approval flow (login + OTP step-up required before any decision)
    Route::get('/approvals/t/{token}', [ApprovalController::class, 'byToken'])->name('approvals.token');
    Route::get('/approvals/{approval}', [ApprovalController::class, 'show'])->name('approvals.show');
    Route::post('/approvals/{approval}/code', [ApprovalController::class, 'sendCode'])->middleware('throttle:otp-send')->name('approvals.code');
    Route::post('/approvals/{approval}/decide', [ApprovalController::class, 'decide'])->middleware('throttle:otp-verify')->name('approvals.decide');
    Route::post('/approvals/{approval}/resend', [ApprovalController::class, 'resend'])->name('approvals.resend');

    Route::get('/attachments/{attachment}', [DocumentController::class, 'attachment'])->name('attachments.show');
    Route::get('/agreements/{agreement}/print', [DocumentController::class, 'agreement'])->name('agreements.print');
    Route::get('/payments/{payment}/receipt', [DocumentController::class, 'receipt'])->name('payments.receipt');
});
