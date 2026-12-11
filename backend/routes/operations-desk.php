<?php

use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\HostApplicationController;
use App\Http\Controllers\HostIdentityVerificationController;
use App\Http\Controllers\SystemAdminDashboardController;
use App\Http\Middleware\EnsureAccountType;
use Illuminate\Support\Facades\Route;

/*
| Delegated administrator desk and system administrator dashboard.
| Registered inside web.php's auth + active group.
*/

// 3. Delegated Administrator Operations Desk (System Administrators also pass this gate)
Route::middleware([EnsureAccountType::class.':admin', 'two-factor.enrolled'])->group(function () {
    Route::get('/admin/dashboard', [AdminDashboardController::class, 'index'])->name('admin.dashboard');
    Route::get('/admin/host-applications', [HostApplicationController::class, 'indexAdmin'])->name('admin.host-applications');
    Route::post('/admin/host-applications/{id}/approve', [HostApplicationController::class, 'approve'])->name('admin.host-applications.approve');
    Route::post('/admin/host-applications/{id}/reject', [HostApplicationController::class, 'reject'])->name('admin.host-applications.reject');
    Route::post('/admin/host-verifications/{verification}/status', [HostIdentityVerificationController::class, 'updateStatus'])->name('admin.host-verification.status')->middleware('throttle:identity-verification');
    Route::get('/admin/host-verifications/{verification}/document', [HostIdentityVerificationController::class, 'viewDocument'])->name('admin.host-verification.document')->middleware('throttle:identity-verification');
});

// 4. System Administrator Root Governance
Route::get('/system-admin/dashboard', [SystemAdminDashboardController::class, 'index'])
    ->middleware([EnsureAccountType::class.':system_admin', 'two-factor.enrolled'])
    ->name('system-admin.dashboard');
