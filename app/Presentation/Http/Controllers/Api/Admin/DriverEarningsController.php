<?php

namespace App\Presentation\Http\Controllers\Api\Admin;

use App\Business\Services\DriverEarningsSettingsService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class DriverEarningsController extends Controller
{
    public function __construct(private readonly DriverEarningsSettingsService $settings)
    {
    }

    public function show()
    {
        return response()->json(['driver_earnings' => $this->settings->current()]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'earnings_per_delivery' => ['required', 'numeric', 'min:0'],
        ]);

        return response()->json([
            'driver_earnings' => $this->settings->update($data),
        ]);
    }
}
