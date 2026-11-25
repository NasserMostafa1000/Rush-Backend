@php
    $current = app()->getLocale();
    $enUrl = route('admin.locale', ['locale' => 'en']);
    $arUrl = route('admin.locale', ['locale' => 'ar']);
@endphp

<div class="fi-locale-switcher flex items-center gap-1 px-2">
    <a
        href="{{ $enUrl }}"
        @class([
            'fi-btn fi-size-sm fi-btn-color-gray relative grid-flow-col items-center justify-center font-semibold outline-none transition duration-75 focus-visible:ring-2 rounded-lg fi-btn-outline px-2.5 py-1 text-sm',
            'ring-2 ring-primary-500' => $current === 'en',
            'opacity-70 hover:opacity-100' => $current !== 'en',
        ])
    >
        EN
    </a>
    <a
        href="{{ $arUrl }}"
        @class([
            'fi-btn fi-size-sm fi-btn-color-gray relative grid-flow-col items-center justify-center font-semibold outline-none transition duration-75 focus-visible:ring-2 rounded-lg fi-btn-outline px-2.5 py-1 text-sm',
            'ring-2 ring-primary-500' => $current === 'ar',
            'opacity-70 hover:opacity-100' => $current !== 'ar',
        ])
    >
        ع
    </a>
</div>
