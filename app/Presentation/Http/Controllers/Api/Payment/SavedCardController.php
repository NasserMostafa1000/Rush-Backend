<?php

namespace App\Presentation\Http\Controllers\Api\Payment;

use App\Business\Services\SavedCardService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class SavedCardController extends Controller
{
    public function __construct(private readonly SavedCardService $cards) {}

    public function index(Request $request)
    {
        return response()->json($this->cards->list($request->user()));
    }

    public function setupIntent(Request $request)
    {
        // The app sends this only after the customer ticked the consent box.
        $request->validate(['consent' => ['accepted']]);

        return response()->json($this->cards->createSetupIntent($request->user()), 201);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'setup_intent_id' => ['required', 'string', 'max:120', 'starts_with:seti_'],
        ]);

        return response()->json($this->cards->confirmSetupIntent($request->user(), $data['setup_intent_id']), 201);
    }

    public function makeDefault(Request $request, string $card)
    {
        return response()->json($this->cards->setDefault($request->user(), $card));
    }

    public function destroy(Request $request, string $card)
    {
        return response()->json($this->cards->delete($request->user(), $card));
    }
}
