<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\LatestAlertController;
use App\Http\Controllers\PaymentProofController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StatementController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/portal');

Route::get('/attachments/{attachment}', AttachmentController::class)
    ->middleware('auth')
    ->name('attachments.show');

Route::get('/reports/{report}/pdf', ReportController::class)
    ->middleware('auth')
    ->name('reports.pdf');

Route::get('/companies/{telco}/statement', StatementController::class)
    ->middleware('auth')
    ->name('statements.pdf');

Route::get('/payments/{transaction}/proof', PaymentProofController::class)
    ->middleware('auth')
    ->name('payments.proof');

Route::get('/alerts/latest', LatestAlertController::class)
    ->middleware('auth')
    ->name('alerts.latest');
