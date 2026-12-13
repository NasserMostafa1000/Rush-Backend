<?php

namespace App\Presentation\Http\Controllers\Api\Driver;

use App\Business\Services\DriverOrderService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class DriverOrderController extends Controller
{
    public function __construct(private readonly DriverOrderService $driverOrders) {}

    public function setOnline(Request $request)
    {
        $data = $request->validate([
            'is_online' => ['required', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        return response()->json(
            $this->driverOrders->setOnline(
                $request->user(),
                (bool) $data['is_online'],
                isset($data['latitude']) ? (float) $data['latitude'] : null,
                isset($data['longitude']) ? (float) $data['longitude'] : null,
            )
        );
    }

    public function available(Request $request)
    {
        return response()->json(
            $this->driverOrders->available($request->user())
        );
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'scope' => ['nullable', 'string', 'in:active,completed,cancelled,history,all'],
        ]);

        return response()->json(
            $this->driverOrders->mine($request->user(), $data['scope'] ?? null)
        );
    }

    public function show(Request $request, string $order)
    {
        return response()->json(
            $this->driverOrders->show($request->user(), $order)
        );
    }

    public function accept(Request $request, string $order)
    {
        return response()->json(
            $this->driverOrders->accept($request->user(), $order)
        );
    }

    public function reject(Request $request, string $order)
    {
        return response()->json(
            $this->driverOrders->reject($request->user(), $order)
        );
    }

    public function arrive(Request $request, string $order)
    {
        $data = $request->validate([
            'stop_type' => ['required', 'string', 'in:pickup,dropoff'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'detail_id' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json(
            $this->driverOrders->markArrived(
                $request->user(),
                $order,
                $data['stop_type'],
                (float) $data['latitude'],
                (float) $data['longitude'],
                $data['detail_id'] ?? null,
            )
        );
    }

    public function cancel(Request $request, string $order)
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(
            $this->driverOrders->cancelAfterDropoffWait(
                $request->user(),
                $order,
                (float) $data['latitude'],
                (float) $data['longitude'],
                $data['reason'] ?? null,
            )
        );
    }

    public function pickedUp(Request $request, string $order)
    {
        $data = $request->validate(['detail_id' => ['nullable', 'string', 'max:20']]);

        return response()->json(
            $this->driverOrders->markPickedUp($request->user(), $order, $data['detail_id'] ?? null)
        );
    }

    public function delivered(Request $request, string $order)
    {
        $data = $request->validate([
            'detail_id' => ['nullable', 'string', 'max:20'],
            'delivery_code' => ['nullable', 'string', 'max:4096'],
            'proof_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        return response()->json(
            $this->driverOrders->markDelivered(
                $request->user(),
                $order,
                $request->file('proof_image'),
                $data['detail_id'] ?? null,
                $data['delivery_code'] ?? null,
            )
        );
    }

    public function earnings(Request $request)
    {
        $data = $request->validate([
            'period' => ['nullable', 'string', 'in:today,7d,month'],
        ]);

        return response()->json(
            $this->driverOrders->earnings($request->user(), $data['period'] ?? '7d')
        );
    }
}
