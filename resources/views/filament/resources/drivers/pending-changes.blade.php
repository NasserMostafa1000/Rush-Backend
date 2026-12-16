@php
    use App\Filament\Support\DriverAdminPresenter as P;

    /** @var \App\Data\Models\User $record */
    $record = $record ?? null;
    $profile = $record?->driverProfile;
    $pending = $profile?->pending_changes ?? [];
    $vehicle = P::currentVehicle($record);
    $files = ['national_id_front_path', 'national_id_back_path', 'personal_photo_path', 'driving_license_front_path'];
    $labels = [
        'name' => __('admin.fields.name'),
        'national_id_number' => __('admin.fields.national_id_number'),
        'national_id_front_path' => __('admin.fields.national_id_front'),
        'national_id_back_path' => __('admin.fields.national_id_back'),
        'personal_photo_path' => __('admin.fields.personal_photo'),
        'driving_license_front_path' => __('admin.fields.driving_license'),
        'emergency_contact_name' => __('admin.fields.emergency_contact_name'),
        'emergency_contact_phone' => __('admin.fields.emergency_contact_phone'),
        'bank_name' => __('admin.fields.bank_name'),
        'iban' => __('admin.fields.iban'),
        'ziina_payment_link' => __('admin.fields.ziina_payment_link'),
        'service_area' => __('admin.fields.service_area'),
    ];
    $rows = [];
    foreach ($pending as $key => $new) {
        if ($key === 'vehicle') {
            $new = (array) $new;
            $type = \App\Data\Models\ServiceTransportation::query()->find($new['service_transportation_id'] ?? null)?->code;
            $rows[] = ['label' => __('admin.driver_changes.field.vehicle'), 'old' => trim(P::vehicleTypeLabel($record).' · '.($vehicle?->model ?? '').' · '.($vehicle?->plate_number ?? ''), ' ·'), 'new' => trim(($type ? __('admin.values.'.$type) : '').' · '.($new['model'] ?? '').' · '.($new['plate_number'] ?? ''), ' ·')];
            if (! empty($new['vehicle_image_path'])) {
                $rows[] = ['label' => __('admin.fields.vehicle_image_path'), 'oldImg' => P::vehicleImageUrl($record), 'newImg' => P::url($new['vehicle_image_path'])];
            }
            if (! empty($new['document_path'])) {
                $rows[] = ['label' => __('admin.fields.document_path'), 'oldImg' => P::vehicleDocumentUrl($record), 'newImg' => P::url($new['document_path'])];
            }
            continue;
        }
        if (in_array($key, $files, true)) {
            $rows[] = ['label' => $labels[$key] ?? $key, 'oldImg' => P::url($profile->{$key}), 'newImg' => P::url($new)];
            continue;
        }
        $old = $key === 'name' ? $record->name : $profile->{$key};
        $rows[] = ['label' => $labels[$key] ?? $key, 'old' => $old ?: '—', 'new' => $new ?: '—'];
    }
@endphp

<div class="space-y-3">
    <p class="text-sm text-gray-600 dark:text-gray-300">
        {{ __('admin.driver_changes.help', ['date' => $profile?->pending_submitted_at?->timezone('Asia/Dubai')->format('d M Y H:i') ?? '—']) }}
    </p>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start text-gray-500">
                    <th class="p-2 text-start">{{ __('admin.driver_changes.item') }}</th>
                    <th class="p-2 text-start">{{ __('admin.driver_changes.current') }}</th>
                    <th class="p-2 text-start">{{ __('admin.driver_changes.new') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr class="border-t border-gray-200 dark:border-gray-700 align-top">
                        <td class="p-2 font-medium">{{ $row['label'] }}</td>
                        @if (array_key_exists('newImg', $row))
                            <td class="p-2">
                                @if ($row['oldImg'])
                                    <a href="{{ $row['oldImg'] }}" target="_blank"><img src="{{ $row['oldImg'] }}" class="h-28 rounded-lg border" alt=""></a>
                                @else — @endif
                            </td>
                            <td class="p-2">
                                @if ($row['newImg'])
                                    <a href="{{ $row['newImg'] }}" target="_blank"><img src="{{ $row['newImg'] }}" class="h-28 rounded-lg border-2 border-success-500" alt=""></a>
                                @else — @endif
                            </td>
                        @else
                            <td class="p-2 text-gray-500">{{ $row['old'] }}</td>
                            <td class="p-2 font-semibold text-success-700 dark:text-success-400">{{ $row['new'] }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
