<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\Order;
use App\Data\Models\SupportTicket;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;

class SupportTicketService
{
    public function __construct(private readonly CloudflareR2Service $r2)
    {
    }

    /**
     * @return array{tickets: list<array<string, mixed>>}
     */
    public function indexForUser(User $user, ?string $status = null): array
    {
        $query = SupportTicket::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at');

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        return [
            'tickets' => $query->limit(100)->get()->map(fn (SupportTicket $t) => $this->present($t))->values()->all(),
        ];
    }

    /**
     * @return array{tickets: list<array<string, mixed>>}
     */
    public function indexForAdmin(?string $status = null): array
    {
        $query = SupportTicket::query()->with('user')->orderByDesc('created_at');

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        return [
            'tickets' => $query->limit(200)->get()->map(fn (SupportTicket $t) => $this->present($t, includeUser: true))->values()->all(),
        ];
    }

    /**
     * @param  array{issue_type: string, subject: string, description: string, order_id?: ?string}  $data
     * @return array{ticket: array<string, mixed>}
     */
    public function create(User $user, array $data, ?UploadedFile $attachment = null): array
    {
        $orderId = isset($data['order_id']) && $data['order_id'] !== ''
            ? strtoupper((string) $data['order_id'])
            : null;

        if ($orderId !== null) {
            $owns = Order::query()->where('id', $orderId)->where('user_id', $user->id)->exists();
            if (! $owns) {
                throw ApiException::make('order_not_found', 'Related order not found for this account.', 404);
            }
        }

        $path = null;
        if ($attachment !== null) {
            $path = $this->r2->upload($attachment, 'support', $user->id);
        }

        $ticket = SupportTicket::query()->create([
            'id' => $this->uniqueTicketId(),
            'user_id' => $user->id,
            'order_id' => $orderId,
            'issue_type' => $data['issue_type'],
            'subject' => $data['subject'],
            'description' => $data['description'],
            'status' => SupportTicket::STATUS_OPEN,
            'attachment_path' => $path,
        ]);

        return ['ticket' => $this->present($ticket)];
    }

    /**
     * @return array{ticket: array<string, mixed>}
     */
    public function showForUser(User $user, string $ticketId): array
    {
        $ticket = SupportTicket::query()
            ->where('id', strtoupper($ticketId))
            ->where('user_id', $user->id)
            ->first();

        if (! $ticket) {
            throw ApiException::make('not_found', 'Ticket not found.', 404);
        }

        return ['ticket' => $this->present($ticket)];
    }

    /**
     * @param  array{status?: string, admin_note?: ?string}  $data
     * @return array{ticket: array<string, mixed>}
     */
    public function updateByAdmin(string $ticketId, array $data): array
    {
        $ticket = SupportTicket::query()->where('id', strtoupper($ticketId))->first();
        if (! $ticket) {
            throw ApiException::make('not_found', 'Ticket not found.', 404);
        }

        $updates = [];
        if (isset($data['status'])) {
            if (! in_array($data['status'], SupportTicket::STATUSES, true)) {
                throw ApiException::make('status_invalid', 'Invalid ticket status.', 422);
            }
            $updates['status'] = $data['status'];
            if (in_array($data['status'], [SupportTicket::STATUS_RESOLVED, SupportTicket::STATUS_CLOSED], true)) {
                $updates['resolved_at'] = now('UTC');
            }
        }
        if (array_key_exists('admin_note', $data)) {
            $updates['admin_note'] = $data['admin_note'];
        }

        if ($updates !== []) {
            $ticket->fill($updates)->save();
        }

        return ['ticket' => $this->present($ticket->fresh('user'), includeUser: true)];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(SupportTicket $ticket, bool $includeUser = false): array
    {
        $payload = [
            'id' => $ticket->id,
            'order_id' => $ticket->order_id,
            'issue_type' => $ticket->issue_type,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'status' => $ticket->status,
            'attachment_url' => $this->r2->url($ticket->attachment_path),
            'admin_note' => $ticket->admin_note,
            'resolved_at' => $ticket->resolved_at?->utc()->toIso8601String(),
            'created_at' => $ticket->created_at?->utc()->toIso8601String(),
            'updated_at' => $ticket->updated_at?->utc()->toIso8601String(),
        ];

        if ($includeUser) {
            $payload['user'] = [
                'public_id' => $ticket->user?->public_id,
                'name' => $ticket->user?->name,
                'phone' => $ticket->user?->phone,
                'email' => $ticket->user?->email,
            ];
        }

        return $payload;
    }

    private function uniqueTicketId(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $id = 'RST-'.$suffix;
        } while (SupportTicket::query()->where('id', $id)->exists());

        return $id;
    }
}
