<?php

namespace App\Presentation\Http\Controllers\Api\Admin;

use App\Business\Services\CodSettlementService;
use App\Business\Services\DriverWalletService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class PayoutController extends Controller
{
    public function __construct(
        private readonly DriverWalletService $wallets,
        private readonly CodSettlementService $cod,
    ) {
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,approved,rejected,paid'],
        ]);

        return response()->json($this->wallets->adminPayouts($data['status'] ?? null));
    }

    public function update(Request $request, string $payout)
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:pending,approved,rejected,paid'],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json($this->wallets->processPayout($payout, $data));
    }

    public function settleCod(Request $request, string $order)
    {
        return response()->json($this->cod->settle($order, $request->user()));
    }
}
