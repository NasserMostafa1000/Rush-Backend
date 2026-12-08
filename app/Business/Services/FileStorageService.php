<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\MediaFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Local server file storage under storage/app/public/{root}/{folder}/…
 * Paths are persisted on domain tables and catalogued in media_files.
 */
class FileStorageService
{
    public const FOLDER_PROFILES = 'profiles';

    public const FOLDER_LICENSES = 'licenses';

    public const FOLDER_DRIVER_ID = 'drivers/id';

    public const FOLDER_DRIVER_PHOTOS = 'drivers/photos';

    public const FOLDER_DRIVER_LICENSES = 'drivers/licenses';

    public const FOLDER_DRIVER_VEHICLES = 'drivers/vehicles';

    public const FOLDER_DRIVER_PROOFS = 'drivers/proofs';

    public const FOLDER_INVOICES = 'invoices';

    public const FOLDER_SUPPORT = 'support';

    /** @return list<string> */
    public static function folders(): array
    {
        return [
            self::FOLDER_PROFILES,
            self::FOLDER_LICENSES,
            self::FOLDER_DRIVER_ID,
            self::FOLDER_DRIVER_PHOTOS,
            self::FOLDER_DRIVER_LICENSES,
            self::FOLDER_DRIVER_VEHICLES,
            self::FOLDER_DRIVER_PROOFS,
            self::FOLDER_INVOICES,
            self::FOLDER_SUPPORT,
        ];
    }

    public function disk(): string
    {
        return (string) config('services.media.disk', 'public');
    }

    public function root(): string
    {
        return trim((string) config('services.media.root', 'rush'), '/');
    }

    public function isFake(): bool
    {
        return (bool) config('services.media.fake', false);
    }

    /**
     * Store upload on the server and return the relative path for DB columns.
     */
    public function upload(UploadedFile $file, string $folder, ?int $uploadedBy = null): string
    {
        $folder = trim($folder, '/');
        if ($folder === '') {
            throw ApiException::make('upload_folder_required', 'Upload folder is required.', 422);
        }

        // Content decides the extension: a client-chosen one could be served as HTML.
        $ext = strtolower($file->extension() ?: 'bin');
        $filename = Str::ulid().'.'.$ext;
        $relativeInsideRoot = $folder.'/'.$filename;
        $root = $this->root();
        $objectKey = $root !== '' ? $root.'/'.$relativeInsideRoot : $relativeInsideRoot;

        if (! $this->isFake()) {
            $stored = Storage::disk($this->disk())->putFileAs(
                $root !== '' ? $root.'/'.$folder : $folder,
                $file,
                $filename,
            );

            if ($stored === false || $stored === null || $stored === '') {
                throw ApiException::make('upload_failed', 'Failed to store file on server.', 502);
            }
        }

        MediaFile::query()->create([
            'public_id' => (string) Str::ulid(),
            'folder' => $folder,
            'path' => $objectKey,
            'disk' => $this->disk(),
            'original_name' => $file->getClientOriginalName() ?: null,
            'mime_type' => $file->getMimeType() ?: null,
            'size_bytes' => (int) ($file->getSize() ?: 0),
            'uploaded_by' => $uploadedBy ?? Auth::id(),
        ]);

        return $objectKey;
    }

    public function delete(?string $relativePath): void
    {
        if ($relativePath === null || $relativePath === '') {
            return;
        }

        $path = ltrim($relativePath, '/');
        if (! $this->isFake()) {
            Storage::disk($this->disk())->delete($path);
        }

        MediaFile::query()->where('path', $path)->delete();
    }

    public function url(?string $relativePath): ?string
    {
        if ($relativePath === null || $relativePath === '') {
            return null;
        }

        // Absolute URLs already stored (legacy) — return as-is.
        if (preg_match('#^https?://#i', $relativePath) === 1) {
            return $relativePath;
        }

        $path = $this->resolveExistingPath(ltrim($relativePath, '/'));
        if ($path === null) {
            return null;
        }

        if ($this->isFake()) {
            $base = rtrim((string) config('services.media.public_url', config('app.url').'/storage'), '/');

            return $base.'/'.$path;
        }

        $publicUrl = trim((string) config('services.media.public_url', ''));
        if ($publicUrl !== '') {
            return rtrim($publicUrl, '/').'/'.$path;
        }

        return Storage::disk($this->disk())->url($path);
    }

    /**
     * The stored file's bytes and type, for sending to a service that reads documents.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function contents(?string $relativePath): ?array
    {
        if ($relativePath === null || $relativePath === '' || $this->isFake()
            || preg_match('#^https?://#i', $relativePath) === 1) {
            return null;
        }
        $path = $this->resolveExistingPath(ltrim($relativePath, '/'));
        if ($path === null) {
            return null;
        }
        $disk = Storage::disk($this->disk());
        $bytes = $disk->get($path);

        return is_string($bytes) ? ['bytes' => $bytes, 'mime' => (string) ($disk->mimeType($path) ?: 'image/jpeg')] : null;
    }

    /**
     * Prefer an on-disk path; tolerate legacy keys that omit/include MEDIA_ROOT.
     */
    private function resolveExistingPath(string $path): ?string
    {
        if ($this->isFake()) {
            return $path;
        }

        $disk = Storage::disk($this->disk());
        $candidates = [$path];
        $root = $this->root();
        if ($root !== '') {
            if (str_starts_with($path, $root.'/')) {
                $candidates[] = substr($path, strlen($root) + 1);
            } else {
                $candidates[] = $root.'/'.$path;
            }
        }

        foreach (array_unique($candidates) as $candidate) {
            if ($disk->exists($candidate)) {
                return $candidate;
            }
        }

        // Missing file: do not emit a URL that 404s in admin.
        return null;
    }

    /**
     * Ensure typed folders exist under the media root on the configured disk.
     */
    public function ensureFolderTree(): void
    {
        if ($this->isFake()) {
            return;
        }

        $disk = Storage::disk($this->disk());
        $root = $this->root();
        foreach (self::folders() as $folder) {
            $dir = $root !== '' ? $root.'/'.$folder : $folder;
            if (! $disk->exists($dir)) {
                $disk->makeDirectory($dir);
            }
        }
    }
}
