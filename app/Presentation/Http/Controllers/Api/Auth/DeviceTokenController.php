<?php

namespace App\Presentation\Http\Controllers\Api\Auth;

use App\Business\Services\DeviceTokenService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class DeviceTokenController extends Controller
{
    public function __construct(private readonly DeviceTokenService $devices)
    {
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['nullable', 'string', 'in:ios,android,web'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json(
            $this->devices->register($request->user(), $data),
            201
        );
    }

    public function destroy(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
        ]);

        return response()->json(
            $this->devices->unregister($request->user(), $data['token'])
        );
    }
}
