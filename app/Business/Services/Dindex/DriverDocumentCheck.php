<?php

namespace App\Business\Services\Dindex;

use App\Business\Exceptions\ApiException;
use App\Business\Services\DriverService;
use App\Business\Services\FileStorageService;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Filament\Support\DriverAdminPresenter;
use Illuminate\Support\Facades\Http;

/**
 * Reads a driver's documents with D-INDEX, compares them with the driver's data and our rules,
 * and keeps the verdict (accept / reject / review) on the driver's profile.
 */
class DriverDocumentCheck
{
    private const MAX_FILE = 9_500_000;

    private const MAX_TOTAL = 13_500_000;

    public function __construct(
        private readonly DindexClient $dindex,
        private readonly FileStorageService $files,
        private readonly DriverService $drivers,
    ) {}

    /**
     * @return array<string, mixed> the verdict as D-INDEX returned it
     */
    public function run(User $driver, bool $applyDecision = false): array
    {
        $profile = $driver->driverProfile;
        if (! $profile) {
            throw ApiException::make('driver_profile_missing', 'This driver has not sent their papers yet.', 422);
        }

        $documents = $this->documents($driver, $profile);
        if ($documents === []) {
            throw ApiException::make('driver_documents_missing', 'This driver has no documents to check.', 422);
        }

        $verdict = $this->dindex->verify([
            'subject' => $this->subject($driver, $profile),
            'documents' => $documents,
            'rules' => array_values((array) config('dindex.driver_rules', [])),
        ]);

        $profile->forceFill(['ai_check' => $verdict, 'ai_checked_at' => now()])->save();

        if ($applyDecision) {
            $this->apply($driver, $verdict);
        }

        return $verdict;
    }

    /** Accept on "accept", reject with the reasons on "reject"; "review" is left for a person. */
    public function apply(User $driver, array $verdict): ?string
    {
        $decision = (string) ($verdict['decision'] ?? 'review');
        if ($decision === 'accept') {
            $this->drivers->setVerificationStatus($driver, DriverProfile::STATUS_APPROVED, null);

            return DriverProfile::STATUS_APPROVED;
        }
        if ($decision === 'reject') {
            $reasons = implode("\n", array_map('strval', (array) ($verdict['reasons'] ?? [])));
            $this->drivers->setVerificationStatus($driver, DriverProfile::STATUS_REJECTED, $reasons ?: 'Documents did not pass the check.');

            return DriverProfile::STATUS_REJECTED;
        }

        return null;
    }

    /** @return array<string, string> */
    private function subject(User $driver, DriverProfile $profile): array
    {
        return array_filter([
            'name' => (string) $driver->name,
            'nationalIdNumber' => (string) $profile->national_id_number,
            'licenseNumber' => (string) $driver->license_number,
        ], fn (string $v): bool => trim($v) !== '');
    }

    /** @return list<array<string, string>> */
    private function documents(User $driver, DriverProfile $profile): array
    {
        $vehicle = DriverAdminPresenter::currentVehicle($driver);
        $candidates = [
            ['national_id', $profile->national_id_front_path],
            ['national_id_back', $profile->national_id_back_path],
            ['driving_license', $profile->driving_license_front_path ?: $driver->license_image_path],
            ['vehicle_registration', $vehicle?->document_path],
        ];

        $documents = [];
        $total = 0;
        foreach ($candidates as [$type, $path]) {
            $document = $this->document($type, $path, $total);
            if ($document !== null) {
                $documents[] = $document;
            }
        }

        return $documents;
    }

    /** @return array<string, string>|null */
    private function document(string $type, ?string $path, int &$total): ?array
    {
        if (! filled($path)) {
            return null;
        }
        if (preg_match('#^https://#i', (string) $path) === 1) {
            return ['type' => $type, 'url' => (string) $path];
        }

        $file = $this->files->contents($path);
        if ($file === null && preg_match('#^http://#i', (string) $path) === 1) {
            $response = Http::timeout(30)->get((string) $path);
            $file = $response->ok() ? ['bytes' => $response->body(), 'mime' => $response->header('Content-Type') ?: 'image/jpeg'] : null;
        }
        if ($file === null) {
            // Not on our disk: a public https link still works for D-INDEX.
            $url = $this->files->url($path);

            return $url && str_starts_with($url, 'https://') ? ['type' => $type, 'url' => $url] : null;
        }

        $size = strlen($file['bytes']);
        if ($size === 0 || $size > self::MAX_FILE || $total + $size > self::MAX_TOTAL) {
            return null;
        }
        $total += $size;

        return ['type' => $type, 'data' => base64_encode($file['bytes']), 'mimeType' => strtok($file['mime'], ';')];
    }
}
