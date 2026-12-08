<?php

namespace App\Business\Mcp\Tools;

use App\Business\Services\Dindex\DriverDocumentCheck;
use App\Business\Services\DriverService;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Support\DriverAdminPresenter;

final class DriverTools extends ToolGroup
{
    public function __construct(
        private readonly DriverService $drivers,
        private readonly DriverDocumentCheck $check,
    ) {}

    public function tools(): array
    {
        $driver = ['driver_id' => self::str("The driver's id (public id from list_drivers) or phone number")];

        return [
            self::tool(
                'list_drivers',
                'Lists Rush drivers with their verification status (incomplete, under_review, approved, rejected), vehicle, whether they are online, and the last AI document check. Use status "under_review" for drivers waiting for approval.',
                [
                    'status' => self::str('Only drivers with this verification status', DriverProfile::STATUSES),
                    'online' => self::bool('Only drivers online now'),
                    'search' => self::str('Name or phone'),
                    'limit' => self::int('How many drivers (default 20)'),
                ],
                [], true,
                fn (array $args, User $admin): array => $this->list($args),
            ),
            self::tool(
                'get_driver',
                "One driver's details: contact, verification status and note, vehicle, documents available, last AI check verdict and reasons.",
                $driver, ['driver_id'], true,
                fn (array $args, User $admin): array => $this->present($this->find((string) $args['driver_id']), true),
            ),
            self::tool(
                'check_driver_documents',
                "Reads the driver's identity card, driving licence and vehicle papers with AI, compares them with the driver's data and Rush's rules, and returns accept, reject or review with reasons. It does not change the driver's status: use approve_driver or reject_driver after.",
                $driver, ['driver_id'], true,
                fn (array $args, User $admin): array => $this->check->run($this->find((string) $args['driver_id'])),
            ),
            self::tool(
                'approve_driver',
                'Approves a driver so they can go online and take orders. The driver gets a notification.',
                $driver, ['driver_id'], false,
                fn (array $args, User $admin): array => $this->setStatus($args, DriverProfile::STATUS_APPROVED),
            ),
            self::tool(
                'reject_driver',
                'Rejects a driver with a note telling them what to fix. The driver gets a notification with the note.',
                $driver + ['note' => self::str('What the driver must fix, shown to the driver')],
                ['driver_id', 'note'], false,
                fn (array $args, User $admin): array => $this->setStatus($args, DriverProfile::STATUS_REJECTED),
                destructive: true,
            ),
        ];
    }

    private function list(array $args): array
    {
        $query = User::query()->where('user_role_id', UserRole::DRIVER)
            ->with(['driverProfile', 'driverVehicles.transportation'])->latest('id');
        if (in_array($args['status'] ?? null, DriverProfile::STATUSES, true)) {
            $query->whereHas('driverProfile', fn ($q) => $q->where('verification_status', $args['status']));
        }
        if (($args['online'] ?? false) === true) {
            $query->whereHas('driverProfile', fn ($q) => $q->where('is_online', true));
        }
        if (filled($term = trim((string) ($args['search'] ?? '')))) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%"));
        }

        return ['drivers' => $query->limit(self::limit($args))->get()->map(fn (User $d) => $this->present($d))->all()];
    }

    private function present(User $driver, bool $full = false): array
    {
        $p = $driver->driverProfile;
        $check = $p?->ai_check;
        $data = [
            'driver_id' => $driver->public_id,
            'name' => $driver->name,
            'phone' => $driver->phone,
            'status' => $p?->verification_status ?? DriverProfile::STATUS_INCOMPLETE,
            'online' => (bool) $p?->is_online,
            'vehicle' => DriverAdminPresenter::vehicleTypeLabel($driver).' · '.DriverAdminPresenter::plateNumber($driver),
            'ai_check' => $check ? ['decision' => $check['decision'] ?? null, 'checked_at' => self::date($p->ai_checked_at)] : null,
        ];
        if ($full) {
            $data += [
                'email' => $driver->email,
                'verification_note' => $p?->verification_note,
                'submitted_at' => self::date($p?->submitted_at),
                'service_area' => $p?->service_area,
                'documents' => [
                    'national_id_front' => filled($p?->national_id_front_path),
                    'national_id_back' => filled($p?->national_id_back_path),
                    'driving_license' => filled($p?->driving_license_front_path ?: $driver->license_image_path),
                    'vehicle_registration' => filled(DriverAdminPresenter::currentVehicle($driver)?->document_path),
                ],
                'ai_check_reasons' => $check['reasons'] ?? [],
            ];
        }

        return $data;
    }

    private function setStatus(array $args, string $status): array
    {
        $driver = $this->find((string) $args['driver_id']);
        $note = $status === DriverProfile::STATUS_REJECTED ? trim((string) ($args['note'] ?? '')) : null;
        if ($status === DriverProfile::STATUS_REJECTED && $note === '') {
            self::fail('A rejection needs a note telling the driver what to fix.');
        }
        $this->drivers->setVerificationStatus($driver, $status, $note);

        return ['driver_id' => $driver->public_id, 'name' => $driver->name, 'status' => $status];
    }

    private function find(string $id): User
    {
        $id = trim($id);
        $digits = preg_replace('/\D+/', '', $id);
        $driver = User::query()->where('user_role_id', UserRole::DRIVER)
            ->with(['driverProfile', 'driverVehicles.transportation'])
            ->where(fn ($q) => $q->where('public_id', $id)
                ->when(strlen((string) $digits) >= 7, fn ($q) => $q->orWhere('phone', 'like', '%'.substr((string) $digits, -9))))
            ->first();

        return $driver ?? self::fail("No driver matches {$id}.");
    }
}
