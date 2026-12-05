<?php
namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageStorage
{
    public function prepare(int $storyId): string
    {
        $disk = Storage::disk('local');
        $directory = 'stories/'.$storyId.'/generated';
        $probe = $directory.'/.write-check-'.Str::uuid();
        $mask = umask(0007);
        try {
            foreach (['stories', 'stories/'.$storyId, $directory] as $relative) {
                $path = $disk->path($relative);
                clearstatcache(true, $path);
                if (is_dir($path)) continue;
                // Flysystem's makeDirectory chmods an EXISTING directory, which fails
                // for a different owner even when shared-group write access is valid.
                // Native mkdir avoids that behavior, including concurrent creation.
                error_clear_last();
                $created = @mkdir($path, config('filesystems.disks.local.permissions.dir.private', 02770));
                $creationError = error_get_last();
                clearstatcache(true, $path);
                if (!$created && !is_dir($path)) throw new \RuntimeException('Cannot create '.$path.': '.($creationError['message'] ?? 'unknown filesystem error'));
                // Only normalize directories this call actually created. Leave existing
                // permissions and ACLs to the server's runtime-permission setup.
                if ($created && PHP_OS_FAMILY !== 'Windows') {
                    if (!chmod($path, config('filesystems.disks.local.permissions.dir.private', 02770))) {
                        throw new \RuntimeException('Cannot set directory permissions for '.$path);
                    }
                }
            }
            if (!$disk->put($probe, 'ok')) throw new \RuntimeException('Cannot write probe file '.$disk->path($probe));
            if (!$disk->delete($probe)) throw new \RuntimeException('Cannot delete probe file '.$disk->path($probe));
            return $directory;
        } catch (\Throwable $error) {
            throw new \RuntimeException('Image storage is not writable at '.$disk->path($directory).'. Cause: '.$error->getMessage().'. Ensure the web server and image queue worker share the storage group and have directory write access. Run php artisan images:check-storage '.$storyId.' as the queue worker user.', 0, $error);
        } finally {
            umask($mask);
        }
    }
}
