<?php

namespace App\Presentation\Http\Controllers\Api\Order;

use App\Business\Services\ReceiptService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    public function __construct(private readonly ReceiptService $receipts)
    {
    }

    public function show(Request $request, string $order)
    {
        return response()->json($this->receipts->forUser($request->user(), $order));
    }

    public function html(Request $request, string $order)
    {
        $html = $this->receipts->htmlForUser($request->user(), $order);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="receipt-'.$order.'.html"',
        ]);
    }
}
