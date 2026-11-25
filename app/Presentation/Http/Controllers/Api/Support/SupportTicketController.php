<?php

namespace App\Presentation\Http\Controllers\Api\Support;

use App\Business\Services\SupportTicketService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class SupportTicketController extends Controller
{
    public function __construct(private readonly SupportTicketService $tickets)
    {
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        return response()->json(
            $this->tickets->indexForUser($request->user(), $data['status'] ?? null)
        );
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'issue_type' => ['required', 'string', 'max:64'],
            'subject' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:5000'],
            'order_id' => ['nullable', 'string', 'max:10'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        $payload = $this->tickets->create(
            $request->user(),
            $data,
            $request->file('attachment'),
        );

        return response()->json($payload, 201);
    }

    public function show(Request $request, string $ticket)
    {
        return response()->json(
            $this->tickets->showForUser($request->user(), $ticket)
        );
    }

    public function adminIndex(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        return response()->json(
            $this->tickets->indexForAdmin($data['status'] ?? null)
        );
    }

    public function adminUpdate(Request $request, string $ticket)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:open,in_progress,resolved,closed'],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(
            $this->tickets->updateByAdmin($ticket, $data)
        );
    }
}
