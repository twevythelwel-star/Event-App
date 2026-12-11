<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\SecurityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SetEventStatusRequest;
use App\Http\Requests\StoreHostEventRequest;
use App\Http\Requests\StoreHostMenuItemRequest;
use App\Http\Requests\UpdateHostEventRequest;
use App\Http\Requests\UpdateHostMenuItemRequest;
use App\Http\Requests\UploadEventMediaRequest;
use App\Http\Requests\UploadHostFlyerRequest;
use App\Http\Requests\UploadMenuPhotoRequest;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Services\EventManagementService;
use App\Services\Events\EventMediaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Event Host editing and creation of their own events and menus for the single-page app.
 */
class HostEventsController extends Controller
{
    public function __construct(
        protected EventManagementService $events,
        protected EventMediaService $media,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rows = $this->events->eventsQuery($request->user())->with(['mediaItems', 'culturalCategories', 'countries', 'dishes', 'customDishes'])->get();

        return response()->json(['data' => EventResource::collection($rows)->resolve($request)]);
    }

    public function store(StoreHostEventRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->run(fn () => $this->present($request, $this->events->createEvent($request->user(), $data)), 201);
    }

    public function update(UpdateHostEventRequest $request, string $eventId): JsonResponse
    {
        $data = $request->validated();
        if ($data === []) {
            return response()->json(['error' => 'Nothing to update.'], 422);
        }

        return $this->run(fn () => $this->present($request, $this->events->updateEvent($request->user(), $eventId, $data)));
    }

    public function setStatus(SetEventStatusRequest $request, string $eventId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->events->setStatus($request->user(), $eventId, $request->validated('status'))));
    }

    public function storeMenuItem(StoreHostMenuItemRequest $request, string $eventId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->events->createMenuItem($request->user(), $eventId, $request->validated())), 201);
    }

    public function updateMenuItem(UpdateHostMenuItemRequest $request, string $eventId, string $itemId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->events->updateMenuItem($request->user(), $eventId, $itemId, $request->validated())));
    }

    public function destroyMenuItem(Request $request, string $eventId, string $itemId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->events->deleteMenuItem($request->user(), $eventId, $itemId)));
    }

    public function uploadFlyer(UploadHostFlyerRequest $request, string $eventId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->media->uploadFlyer(
            $request->user(), $eventId, $request->file('flyer'), $request->validated('alt_text'),
            $request->focalPoint('x'), $request->focalPoint('y'),
            $request->crop(),
        )));
    }

    public function removeFlyer(Request $request, string $eventId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->media->removeFlyer($request->user(), $eventId)));
    }

    public function uploadEventMedia(UploadEventMediaRequest $request, string $eventId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->media->uploadEventMedia(
            $request->user(), $eventId, $request->file('photo'), $request->validated('media_type'), $request->validated('alt_text'),
            $request->focalPoint('x'), $request->focalPoint('y'),
            $request->crop(),
        )), 201);
    }

    public function removeEventMedia(Request $request, string $eventId, string $mediaId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->media->removeEventMedia($request->user(), $eventId, $mediaId)));
    }

    public function uploadMenuPhoto(UploadMenuPhotoRequest $request, string $eventId, string $itemId): JsonResponse
    {
        return $this->run(fn () => $this->present($request, $this->media->uploadMenuPhoto($request->user(), $eventId, $itemId, $request->file('photo'))));
    }

    private function present(Request $request, Event $event): array
    {
        return ['data' => (new EventResource($event))->resolve($request)];
    }

    private function run(callable $action, int $status = 200): JsonResponse
    {
        try {
            return response()->json($action(), $status);
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => $e->getMessage() ?: 'Not found.'], 404);
        } catch (SecurityException $e) {
            return response()->json(['error' => $e->getMessage()], 403);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
