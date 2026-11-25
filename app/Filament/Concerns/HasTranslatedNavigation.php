<?php

namespace App\Filament\Concerns;

trait HasTranslatedNavigation
{
    /** Navigation / plural model key under admin.nav / admin.models */
    abstract protected static function translationKey(): string;

    /** Singular model key under admin.models */
    abstract protected static function singularTranslationKey(): string;

    /** Group key under admin.groups */
    abstract protected static function navigationGroupKey(): string;

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.'.static::translationKey());
    }

    public static function getModelLabel(): string
    {
        return __('admin.models.'.static::singularTranslationKey());
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.models.'.static::translationKey());
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.'.static::navigationGroupKey());
    }
}
