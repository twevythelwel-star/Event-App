<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreSurveyResponseRequest;
use App\Models\EventSurveyResponse;
use App\Services\Surveys\PostEventSurveyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * The post-event NPS survey. Reached only through the signed link in the survey message, so it works for guests
 * without an account; the signature is the proof the person bought the order.
 */
class EventSurveyController extends Controller
{
    public function show(Request $request, string $order, PostEventSurveyService $surveys): View
    {
        $model = StoreSurveyResponseRequest::eligibleOrderOrFail($order);
        $response = EventSurveyResponse::with('reengagementCode')->where('order_id', $model->id)->first();

        return view('surveys.post-event', [
            'order' => $model,
            'event' => $model->event,
            'response' => $response,
            'nextEvent' => $response ? $surveys->nextEvent($model) : null,
            // Re-sign for the POST, so the form keeps working until the link expires.
            'action' => URL::temporarySignedRoute('surveys.store', now()->addHours(2), ['order' => $model->id]),
        ]);
    }

    public function store(StoreSurveyResponseRequest $request, PostEventSurveyService $surveys): RedirectResponse
    {
        $model = $request->order();
        $data = $request->validated();
        $surveys->respond($model, (int) $data['score'], $data['comment'] ?? null);

        return redirect()->to($surveys->surveyUrl($model))->with('status', 'Thanks — your answer goes straight to the organizer.');
    }
}
