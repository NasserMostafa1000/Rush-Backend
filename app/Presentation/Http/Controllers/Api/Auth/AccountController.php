<?php

namespace App\Presentation\Http\Controllers\Api\Auth;

use App\Business\Services\AccountService;
use App\Data\Models\AccountRecoveryRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function __construct(private readonly AccountService $accounts)
    {
    }

    /** What deleting the account removes, and anything blocking it. */
    public function deletionSummary(Request $request)
    {
        return response()->json(['summary' => $this->accounts->deletionSummary($request->user())]);
    }

    /** Soft-delete the signed-in account after a fresh SMS code to its phone. */
    public function destroy(Request $request)
    {
        $data = $request->validate([
            'otp_token' => ['nullable', 'string'],
            'password' => ['nullable', 'string', 'max:191'],
            'reason' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ]);
        $this->accounts->delete($request->user(), $data['otp_token'] ?? null, $data['reason'] ?? null, $data['password'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function recoveryOptions(Request $request)
    {
        $data = $request->validate(['old_phone' => ['required', 'string', 'max:32']]);

        return response()->json(['options' => $this->accounts->recoveryOptions($data['old_phone'])]);
    }

    public function recoveryEmailCode(Request $request)
    {
        $data = $request->validate(['old_phone' => ['required', 'string', 'max:32']]);
        $this->accounts->sendRecoveryEmailCode($data['old_phone']);

        return response()->json(['ok' => true]);
    }

    public function submitRecovery(Request $request)
    {
        $data = $request->validate([
            'old_phone' => ['required', 'string', 'max:32'],
            'new_phone' => ['required', 'string', 'max:32'],
            'new_phone_token' => ['nullable', 'string'],
            'method' => ['required', 'in:'.implode(',', AccountRecoveryRequest::METHODS)],
            'password' => ['nullable', 'string', 'max:191'],
            'email_code' => ['nullable', 'string', 'max:10'],
            'emergency_token' => ['nullable', 'string'],
            'emirates_id' => ['nullable', 'string', 'max:32'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'id_front' => ['nullable', 'image', 'max:8192'],
            'selfie' => ['nullable', 'image', 'max:8192'],
        ]);
        $req = $this->accounts->submitRecovery($data, $request->file('id_front'), $request->file('selfie'));

        return response()->json(['request' => [
            'id' => $req->id,
            'status' => $req->status,
            'status_token' => $req->getAttribute('plain_status_token'),
        ]], 201);
    }

    public function recoveryStatus(Request $request)
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'status_token' => ['required', 'string', 'max:64'],
        ]);

        return response()->json(['request' => $this->accounts->recoveryStatus((int) $data['id'], $data['status_token'])]);
    }
}
