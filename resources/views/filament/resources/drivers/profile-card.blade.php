@php
    use App\Filament\Support\DriverAdminPresenter;

    /** @var \App\Data\Models\User $record */
    $record = $record ?? $getRecord ?? null;
    $photo = DriverAdminPresenter::personalPhotoUrl($record);
    $status = $record->driverProfile?->verification_status ?? 'incomplete';
    $statusLabel = __('admin.driver_status.'.$status);
    if ($statusLabel === 'admin.driver_status.'.$status) {
        $statusLabel = str_replace('_', ' ', $status);
    }
    $online = (bool) ($record->driverProfile?->is_online);
    $onlineLabel = $online ? __('admin.presence.online') : __('admin.presence.offline');
    $vehicle = DriverAdminPresenter::currentVehicle($record);
    $typeCode = DriverAdminPresenter::vehicleTypeCode($record);
    $typeLabel = $typeCode
        ? __('admin.vehicle_types.'.$typeCode)
        : DriverAdminPresenter::vehicleTypeLabel($record);
    if ($typeCode && $typeLabel === 'admin.vehicle_types.'.$typeCode) {
        $typeLabel = DriverAdminPresenter::vehicleTypeLabel($record);
    }
    $plate = DriverAdminPresenter::plateNumber($record);
    $area = $record->driverProfile?->service_area ?: '—';
    $nationalId = $record->driverProfile?->national_id_number ?: '—';
    $initials = collect(preg_split('/\s+/', trim((string) $record->name) ?: 'D'))
        ->filter()
        ->take(2)
        ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
        ->implode('');
@endphp

<div class="rush-driver-card" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <div class="rush-driver-card__hero">
        <div class="rush-driver-card__identity">
            <div class="rush-driver-card__avatar-wrap">
                @if ($photo)
                    <img src="{{ $photo }}" alt="{{ $record->name }}" class="rush-driver-card__avatar" />
                @else
                    <div class="rush-driver-card__avatar rush-driver-card__avatar--fallback">{{ $initials }}</div>
                @endif
                <span class="rush-driver-card__online {{ $online ? 'is-on' : 'is-off' }}"
                      title="{{ $onlineLabel }}"></span>
            </div>

            <div class="rush-driver-card__meta">
                <p class="rush-driver-card__eyebrow">{{ __('admin.sections.driver_card') }}</p>
                <h2 class="rush-driver-card__name">{{ $record->name ?: '—' }}</h2>
                <p class="rush-driver-card__phone" dir="ltr">{{ $record->phone ?: '—' }}</p>
                <div class="rush-driver-card__badges">
                    <span class="rush-driver-card__badge rush-driver-card__badge--{{ $status }}">
                        {{ $statusLabel }}
                    </span>
                    <span class="rush-driver-card__badge rush-driver-card__badge--soft">{{ $area }}</span>
                    <span class="rush-driver-card__badge rush-driver-card__badge--soft">{{ $onlineLabel }}</span>
                </div>
            </div>
        </div>

        <div class="rush-driver-card__vehicle">
            <div class="rush-driver-card__vehicle-icon" aria-hidden="true">
                @if ($typeCode === 'motorcycle')
                    <svg viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <circle cx="16" cy="44" r="10" stroke="currentColor" stroke-width="3"/>
                        <circle cx="48" cy="44" r="10" stroke="currentColor" stroke-width="3"/>
                        <path d="M26 44h12l6-14H30l-4 8H16" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M34 30l8-10h8" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                @else
                    <svg viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M10 40h44l-4-14H18L10 40Z" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/>
                        <path d="M18 26l4-8h16l6 8" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/>
                        <circle cx="20" cy="44" r="5" fill="currentColor"/>
                        <circle cx="44" cy="44" r="5" fill="currentColor"/>
                    </svg>
                @endif
            </div>
            <div class="rush-driver-card__vehicle-copy">
                <p class="rush-driver-card__vehicle-type">{{ $typeLabel }}</p>
                <p class="rush-driver-card__plate">{{ $plate }}</p>
                @if ($vehicle)
                    <p class="rush-driver-card__vehicle-detail">
                        {{ trim(implode(' · ', array_filter([$vehicle->model, $vehicle->color]))) ?: '—' }}
                    </p>
                @endif
            </div>
        </div>
    </div>

    <div class="rush-driver-card__grid">
        <div class="rush-driver-card__stat">
            <span class="rush-driver-card__stat-label">{{ __('admin.fields.national_id_number') }}</span>
            <span class="rush-driver-card__stat-value" dir="ltr">{{ $nationalId }}</span>
        </div>
        <div class="rush-driver-card__stat">
            <span class="rush-driver-card__stat-label">{{ __('admin.fields.email') }}</span>
            <span class="rush-driver-card__stat-value">{{ $record->email ?: '—' }}</span>
        </div>
        <div class="rush-driver-card__stat">
            <span class="rush-driver-card__stat-label">{{ __('admin.fields.preferred_language') }}</span>
            <span class="rush-driver-card__stat-value">
                {{ match ($record->preferred_language) {
                    'ar' => __('admin.langs.ar'),
                    'en' => __('admin.langs.en'),
                    default => $record->preferred_language ?: '—',
                } }}
            </span>
        </div>
        <div class="rush-driver-card__stat">
            <span class="rush-driver-card__stat-label">{{ __('admin.fields.public_id') }}</span>
            <span class="rush-driver-card__stat-value" dir="ltr">{{ $record->public_id }}</span>
        </div>
        <div class="rush-driver-card__stat">
            <span class="rush-driver-card__stat-label">{{ __('admin.fields.submitted_at') }}</span>
            <span class="rush-driver-card__stat-value">
                {{ optional($record->driverProfile?->submitted_at)->toDayDateTimeString() ?: '—' }}
            </span>
        </div>
    </div>
</div>
