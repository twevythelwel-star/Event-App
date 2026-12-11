<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogService;
use App\Support\UploadedImage;
use App\Traits\RespondsToSettingsPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Settings → Profile: the uploaded profile photo (external avatar URLs are set through the profile form).
 */
class ProfilePhotoController extends Controller
{
    use RespondsToSettingsPage;

    /**
     * Upload a profile photo. The image is verified by content (not the browser's
     * claimed type), downscaled to at most 512px, and stored on the public disk
     * under avatars/. External avatar URLs remain supported via the profile form.
     */
    public function uploadAvatar(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['avatar' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048']]);
        $user = $request->user();

        $image = UploadedImage::reencode($request->file('avatar'), 512);
        if (is_string($image)) {
            return $this->respondError($request, $image);
        }
        ['bytes' => $bytes, 'ext' => $ext] = $image;

        $path = "avatars/{$user->id}/".Str::uuid().".{$ext}";
        Storage::disk('public')->put($path, $bytes);

        self::deleteManagedAvatar($user);
        $user->avatar_url = Storage::disk('public')->url($path);
        $user->save();

        AuditLogService::log(
            action: 'avatar_updated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User uploaded a new profile photo.',
            actor: $user
        );

        return $this->respond($request, 'Your photo was updated.', ['avatar_url' => $user->avatar_url], '#profile');
    }

    /** Remove an uploaded photo (external avatar URLs are cleared via the profile form). */
    public function removeAvatar(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        self::deleteManagedAvatar($user);
        if ($user->avatar_url !== null) {
            $user->avatar_url = null;
            $user->save();
        }

        AuditLogService::log(
            action: 'avatar_removed',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User removed their profile photo.',
            actor: $user
        );

        return $this->respond($request, 'Your photo was removed.', ['avatar_url' => null], '#profile');
    }

    private static function deleteManagedAvatar(User $user): void
    {
        $url = (string) $user->avatar_url;
        $marker = '/storage/avatars/';
        $pos = strpos($url, $marker);
        if ($pos === false) {
            return;
        }
        $path = 'avatars/'.substr($url, $pos + strlen($marker));
        Storage::disk('public')->delete($path);
    }
}
