<?php

namespace App\Presentation\Http\Controllers\Api\Driver;

use App\Business\Services\CodSettlementService;
use App\Business\Services\DriverWalletService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class DriverWalletController extends Controller
{
    public function __construct(
        private readonly DriverWalletService $wallets,
        private readonly CodSettlementService $cod,
    ) {
    }

    public function show(Request $request)
    {
        return response()->json($this->wallets->dashboard($request->user()));
    }

    public function requestPayout(Request $request)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['nullable', 'string', 'in:bank,ziina'],
        ]);

        return response()->json(
            $this->wallets->requestPayout($request->user(), (float) $data['amount'], $data['method'] ?? null),
            201
        );
    }

    public function cod(Request $request)
    {
        return response()->json($this->cod->driverSummary($request->user()));
    }
}
