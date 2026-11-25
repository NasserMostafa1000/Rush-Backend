<?php

namespace App\Presentation\Http\Controllers\Api\Catalog;

use App\Business\Services\CatalogService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function __construct(private readonly CatalogService $catalog)
    {
    }

    public function services()
    {
        return response()->json(['services' => $this->catalog->services()]);
    }

    public function deliveryPreferences()
    {
        return response()->json(['delivery_preferences' => $this->catalog->deliveryPreferences()]);
    }

    public function deliverySpeeds()
    {
        return response()->json(['delivery_speeds' => $this->catalog->deliverySpeeds()]);
    }

    public function updateService(Request $request, int $service)
    {
        $data = $request->validate([
            'standard_price' => ['nullable', 'numeric', 'min:0'],
            'rushing_time_price' => ['nullable', 'numeric', 'min:0'],
            'service_name' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json([
            'service' => $this->catalog->updateService($service, $data),
        ]);
    }
}
