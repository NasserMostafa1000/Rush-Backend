<?php

namespace App\Presentation\Http\Controllers\Api\Legal;

use App\Business\Services\LegalContentService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use InvalidArgumentException;

class LegalContentController extends Controller
{
    public function __construct(
        private readonly LegalContentService $legal,
    ) {
    }

    public function show(string $audience, string $doc)
    {
        try {
            return response()->json([
                'legal' => $this->legal->get($audience, $doc),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function update(Request $request, string $audience, string $doc)
    {
        $data = $request->validate([
            'locales' => ['required', 'array'],
            'locales.en' => ['required', 'array'],
            'locales.ar' => ['required', 'array'],
            'locales.en.title' => ['nullable', 'string'],
            'locales.ar.title' => ['nullable', 'string'],
            'locales.en.notice_label' => ['nullable', 'string'],
            'locales.ar.notice_label' => ['nullable', 'string'],
            'locales.en.notice' => ['nullable', 'string'],
            'locales.ar.notice' => ['nullable', 'string'],
            'locales.en.footer_title' => ['nullable', 'string'],
            'locales.ar.footer_title' => ['nullable', 'string'],
            'locales.en.footer_tagline' => ['nullable', 'string'],
            'locales.ar.footer_tagline' => ['nullable', 'string'],
            'locales.en.sections' => ['nullable', 'array'],
            'locales.ar.sections' => ['nullable', 'array'],
            'locales.en.sections.*.title' => ['nullable', 'string'],
            'locales.en.sections.*.body' => ['nullable', 'string'],
            'locales.ar.sections.*.title' => ['nullable', 'string'],
            'locales.ar.sections.*.body' => ['nullable', 'string'],
        ]);

        try {
            return response()->json([
                'legal' => $this->legal->update($audience, $doc, $data),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }
}
