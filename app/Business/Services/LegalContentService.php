<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Services\Concerns\ProvidesDefaultLegalContent;
use App\Data\Models\AppSetting;
use InvalidArgumentException;

/**
 * CMS legal docs (terms / privacy) for customer + driver apps.
 *
 * Stored in AppSetting as JSON per audience+doc; served via public API with SmartCache.
 */
class LegalContentService
{
    use ProvidesDefaultLegalContent;

    public const AUDIENCES = ['customer', 'driver'];
    public const DOCS = ['terms', 'privacy'];

    public function __construct(
        private readonly SmartCache $cache,
    ) {
    }

    public static function cacheKey(string $audience, string $doc): string
    {
        return 'rush:catalog:legal:'.$audience.':'.$doc;
    }

    public function get(string $audience, string $doc): array
    {
        $audience = $this->assertAudience($audience);
        $doc = $this->assertDoc($doc);

        return $this->cache->remember(self::cacheKey($audience, $doc), function () use ($audience, $doc) {
            $raw = AppSetting::getValue($this->settingKey($audience, $doc));
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                $decoded = $this->defaults($audience, $doc);
            }

            return $this->normalize($audience, $doc, $decoded);
        });
    }

    /**
     * @param  array<string, mixed>  $payload  expects locales.en / locales.ar shape
     */
    public function update(string $audience, string $doc, array $payload): array
    {
        $audience = $this->assertAudience($audience);
        $doc = $this->assertDoc($doc);

        $normalized = $this->normalize($audience, $doc, $payload);
        AppSetting::setValue(
            $this->settingKey($audience, $doc),
            json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $this->cache->forget(self::cacheKey($audience, $doc));

        return $this->get($audience, $doc);
    }

    public function warmAll(): void
    {
        foreach (self::AUDIENCES as $audience) {
            foreach (self::DOCS as $doc) {
                $this->get($audience, $doc);
            }
        }
    }

    private function settingKey(string $audience, string $doc): string
    {
        return "legal.{$audience}.{$doc}";
    }

    private function assertAudience(string $audience): string
    {
        $audience = strtolower(trim($audience));
        if (! in_array($audience, self::AUDIENCES, true)) {
            throw new InvalidArgumentException('Invalid legal audience.');
        }

        return $audience;
    }

    private function assertDoc(string $doc): string
    {
        $doc = strtolower(trim($doc));
        if (! in_array($doc, self::DOCS, true)) {
            throw new InvalidArgumentException('Invalid legal document.');
        }

        return $doc;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{audience: string, doc: string, locales: array{en: array, ar: array}}
     */
    private function normalize(string $audience, string $doc, array $payload): array
    {
        $localesIn = is_array($payload['locales'] ?? null) ? $payload['locales'] : $payload;
        $defaults = $this->defaults($audience, $doc);

        return [
            'audience' => $audience,
            'doc' => $doc,
            'locales' => [
                'en' => $this->normalizeLocale($localesIn['en'] ?? [], $defaults['locales']['en']),
                'ar' => $this->normalizeLocale($localesIn['ar'] ?? [], $defaults['locales']['ar']),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $locale
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    private function normalizeLocale(array $locale, array $fallback): array
    {
        $sections = [];
        $rawSections = $locale['sections'] ?? $fallback['sections'];
        if (is_array($rawSections)) {
            foreach ($rawSections as $section) {
                if (! is_array($section)) {
                    continue;
                }
                $title = trim((string) ($section['title'] ?? ''));
                $body = trim((string) ($section['body'] ?? ''));
                if ($title === '' && $body === '') {
                    continue;
                }
                $sections[] = [
                    'title' => $title,
                    'body' => $body,
                ];
            }
        }
        if ($sections === []) {
            $sections = $fallback['sections'];
        }

        return [
            'title' => trim((string) ($locale['title'] ?? $fallback['title'])),
            'notice_label' => trim((string) ($locale['notice_label'] ?? $fallback['notice_label'])),
            'notice' => trim((string) ($locale['notice'] ?? $fallback['notice'])),
            'sections' => $sections,
            'footer_title' => trim((string) ($locale['footer_title'] ?? $fallback['footer_title'])),
            'footer_tagline' => trim((string) ($locale['footer_tagline'] ?? $fallback['footer_tagline'])),
        ];
    }
}
