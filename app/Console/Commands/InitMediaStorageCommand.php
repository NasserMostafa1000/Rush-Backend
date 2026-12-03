<?php

namespace App\Console\Commands;

use App\Business\Services\FileStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class InitMediaStorageCommand extends Command
{
    protected $signature = 'rush:media-init';

    protected $description = 'Create local media folder tree under storage/app/public and ensure storage:link';

    public function handle(FileStorageService $files): int
    {
        $link = public_path('storage');
        $target = storage_path('app/public');
        if (! File::exists($link)) {
            $this->call('storage:link');
        } else {
            $this->line("storage link ok: {$link}");
        }

        $files->ensureFolderTree();
        $root = $files->root();
        $this->info('Media root: storage/app/public/'.($root !== '' ? $root.'/' : ''));
        foreach (FileStorageService::folders() as $folder) {
            $this->line(' - '.$folder);
        }

        $this->info('Public base URL: '.$files->url($root !== '' ? $root : ''));

        return self::SUCCESS;
    }
}
