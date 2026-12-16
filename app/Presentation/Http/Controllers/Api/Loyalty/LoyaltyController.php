<?php

namespace App\Presentation\Http\Controllers\Api\Loyalty;

use App\Business\Services\LoyaltyPointsService;
use App\Business\Services\LoyaltyService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class LoyaltyController extends Controller
{
    public function __construct(private readonly LoyaltyService $loyalty)
    {
    }

    public function info()
    {
        return response()->json(['loyalty' => $this->loyalty->info()]);
    }

    public function history(Request $request, LoyaltyPointsService $points)
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($points->history($request->user(), (int) ($data['per_page'] ?? 20)));
    }

    /** Customer: convert loyalty points to AED in the balance. */
    public function redeem(Request $request, LoyaltyPointsService $points)
    {
        $data = $request->validate(['points' => ['nullable', 'integer', 'min:1']]);

        return response()->json(
            $points->redeemToWallet($request->user(), isset($data['points']) ? (int) $data['points'] : null),
        );
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'aed_per_point' => ['nullable', 'numeric', 'min:0'],
            'invite_reward_points' => ['nullable', 'integer', 'min:0'],
            'min_completed_orders_for_invite' => ['nullable', 'integer', 'min:1'],
            'invites_per_reward' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'loyalty' => $this->loyalty->updateSettings($data),
        ]);
    }
}
