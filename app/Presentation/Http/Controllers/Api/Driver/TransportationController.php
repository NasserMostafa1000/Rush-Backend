<?php

namespace App\Presentation\Http\Controllers\Api\Driver;

use App\Business\Services\DriverService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class TransportationController extends Controller
{
    public function __construct(private readonly DriverService $drivers)
    {
    }

    public function index()
    {
        return response()->json([
            'transportations' => $this->drivers->listTransportations(),
        ]);
    }

    public function update(Request $request, int $transportation)
    {
        $data = $request->validate([
            'surcharge_price' => ['nullable', 'numeric', 'min:0'],
            'label' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json([
            'transportation' => $this->drivers->updateTransportation($transportation, $data),
        ]);
    }
}
