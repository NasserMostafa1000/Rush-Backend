<?php

namespace App\Business\Services;

use Illuminate\Http\UploadedFile;

/**
 * @deprecated Use FileStorageService. Kept as a thin delegate so existing
 * constructors/presenters keep working after moving off Cloudflare R2.
 */
class CloudflareR2Service
{
    public function __construct(private readonly FileStorageService $files)
    {
    }

    public function upload(UploadedFile $file, string $folder, ?int $uploadedBy = null): string
    {
        return $this->files->upload($file, $folder, $uploadedBy);
    }

    public function url(?string $relativePath): ?string
    {
        return $this->files->url($relativePath);
    }

    public function delete(?string $relativePath): void
    {
        $this->files->delete($relativePath);
    }
}
