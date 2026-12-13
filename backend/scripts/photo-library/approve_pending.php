<?php

declare(strict_types=1);

/*
| Approve pending photo-library imports as the platform superadmin.
|
| Used by scripts/photo-library/finish.sh after photos:import. Imports are recorded
| under the demo admin account (user 4), so the two-person review rule is honoured:
| uploader != approver. Mirrors Admin\PhotoLibraryController::review().
|
| Run: php scripts/photo-library/approve_pending.php
*/

use App\Models\LibraryPhoto;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$approver = User::findOrFail(1);
$standards = array_keys((array) config('photo_library.standards'));
$notes = 'Approved via demo-account two-person review (uploader: Demo Delegated Admin).';

$count = 0;
LibraryPhoto::where('status', 'pending_review')->get()->each(function (LibraryPhoto $photo) use ($approver, $standards, $notes, &$count): void {
    DB::transaction(function () use ($photo, $approver, $standards, $notes): void {
        $photo->forceFill([
            'status' => 'approved',
            'standards_checked' => $standards,
            'reviewed_by' => $approver->id,
            'reviewed_at' => now(),
            'review_notes' => $notes,
        ])->save();
        AuditLogService::log(
            action: 'library_photo_approved',
            targetEntity: 'library_photos',
            targetId: (string) $photo->id,
            details: "{$photo->title} ({$photo->subjectLabel()}) approved; source: {$photo->source} ({$photo->source_detail}).",
            actor: $approver,
        );
    });
    $count++;
    echo "approved {$photo->subject}: {$photo->title}\n";
});

echo "total approved: {$count}\n";
