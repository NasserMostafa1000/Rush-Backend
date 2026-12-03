@php
    use App\Filament\Support\DriverAdminPresenter;

    /** @var \App\Data\Models\User $record */
    $record = $record ?? $getRecord ?? null;
    $items = [
        [
            'label' => __('admin.fields.personal_photo'),
            'url' => DriverAdminPresenter::personalPhotoUrl($record),
        ],
        [
            'label' => __('admin.fields.driving_license'),
            'url' => DriverAdminPresenter::licenseUrl($record),
        ],
        [
            'label' => __('admin.fields.national_id_front'),
            'url' => DriverAdminPresenter::idFrontUrl($record),
        ],
        [
            'label' => __('admin.fields.national_id_back'),
            'url' => DriverAdminPresenter::idBackUrl($record),
        ],
        [
            'label' => __('admin.fields.vehicle_image_path'),
            'url' => DriverAdminPresenter::vehicleImageUrl($record),
        ],
        [
            'label' => __('admin.fields.document_path'),
            'url' => DriverAdminPresenter::vehicleDocumentUrl($record),
        ],
    ];
@endphp

<div class="rush-docs-gallery" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    @foreach ($items as $item)
        <div class="rush-docs-gallery__card">
            <p class="rush-docs-gallery__label">{{ $item['label'] }}</p>
            @if (! empty($item['url']))
                <a href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer" class="rush-docs-gallery__link">
                    <img src="{{ $item['url'] }}" alt="{{ $item['label'] }}" class="rush-docs-gallery__img" loading="lazy" />
                    <span class="rush-docs-gallery__open">{{ __('admin.actions.open_full_image') }}</span>
                </a>
            @else
                <div class="rush-docs-gallery__empty">{{ __('admin.fields.no_image') }}</div>
            @endif
        </div>
    @endforeach
</div>

<style>
    .rush-docs-gallery {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
        gap: 1rem;
    }
    .rush-docs-gallery__card {
        border: 1px solid rgba(148, 163, 184, 0.35);
        border-radius: 16px;
        overflow: hidden;
        background: rgba(15, 23, 42, 0.03);
    }
    .rush-docs-gallery__label {
        margin: 0;
        padding: 0.65rem 0.85rem;
        font-size: 0.82rem;
        font-weight: 700;
    }
    .rush-docs-gallery__link {
        display: block;
        text-decoration: none;
        color: inherit;
    }
    .rush-docs-gallery__img {
        display: block;
        width: 100%;
        height: 210px;
        object-fit: cover;
        background: #0f172a10;
    }
    .rush-docs-gallery__open {
        display: block;
        padding: 0.55rem 0.85rem;
        font-size: 0.75rem;
        font-weight: 700;
        color: #65a30d;
    }
    .rush-docs-gallery__empty {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 210px;
        color: #94a3b8;
        font-size: 0.85rem;
        font-weight: 600;
    }
</style>
