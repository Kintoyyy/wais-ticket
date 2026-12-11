<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\BackupDownloadController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\DeviceGraphController;
use App\Http\Controllers\GithubWebhookController;
use App\Http\Controllers\InboxFileController;
use App\Http\Controllers\InviteController;
use App\Http\Controllers\LatestAlertController;
use App\Http\Controllers\PagerAnswerController;
use App\Http\Controllers\PaymentProofController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StatementController;
use App\Http\Controllers\SubmittedProofController;
use App\Http\Controllers\ViewAsController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/portal');

Route::get('/backups/{name}', BackupDownloadController::class)
    ->middleware('auth')
    ->where('name', 'wais-[0-9-]+(-[a-z-]+)?\\.zip')
    ->name('backups.download');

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

Route::get('/bills/{transaction}', BillController::class)
    ->middleware('auth')
    ->name('bills.pdf');

Route::post('/view-as/stop', ViewAsController::class)
    ->middleware('auth')
    ->name('view-as.stop');

Route::get('/receipts/{transaction}', ReceiptController::class)
    ->middleware('auth')
    ->name('receipts.pdf');

Route::get('/payments/sent/{submission}/proof', SubmittedProofController::class)
    ->middleware('auth')
    ->name('payments.sent-proof');

Route::get('/alerts/latest', LatestAlertController::class)
    ->middleware('auth')
    ->name('alerts.latest');

Route::get('/devices/{asset}/graphs/{type}', DeviceGraphController::class)
    ->middleware('auth')
    ->name('devices.graph');

Route::post('/pager/{call}', PagerAnswerController::class)
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('pager.answer');

Route::post('/github/webhook', GithubWebhookController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:60,1')
    ->name('github.webhook');

Route::get('/inbox/{email}/files/{file}', InboxFileController::class)
    ->middleware('auth')
    ->whereUuid(['email', 'file'])
    ->name('inbox.file');

Route::get('/invite/{user}/{code}', InviteController::class)
    ->middleware('throttle:30,1')
    ->name('invite');
