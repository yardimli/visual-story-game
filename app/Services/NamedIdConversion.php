<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Offline, two-phase conversion: plan first, copy files, commit references, remove originals. */
class NamedIdConversion
{
    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    private const PRIVATE = ['request_key', 'claim_key', 'remote_id', 'origin_job_id', 'provider_request_id', 'prompt_id', 'worker_id', 'public_play_token', 'remember_token', 'password', 'token'];

    private array $mapping = [];

    private array $numbers = [];

    private array $paths = [];

    private array $flagMaps = [];

    public function plan(): array
    {
        $this->mapping = [];
        $this->paths = [];
        $this->flagMaps = [];
        $this->numbers = DB::table('named_id_counters')->pluck('highest_number', 'prefix')->all();
        $stories = DB::table('stories')->pluck('title', 'id')->all();
        $tables = [];
        // Read every application table with a stable primary key; framework queues/sessions are not game documents.
        foreach (DB::connection()->getDoctrineSchemaManager()->listTableNames() as $table) {
            if (in_array($table, ['named_id_counters', 'migrations', 'jobs', 'failed_jobs', 'job_batches', 'sessions', 'password_reset_tokens', 'personal_access_tokens', 'cache', 'cache_locks', 'users'])) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            if (! in_array('id', $columns)) {
                continue;
            }
            $tables[$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
        }
        $priority = array_flip(['story_characters', 'video_generations', 'stories', 'story_pages', 'scene_extractions', 'container_plans']);
        uksort($tables, fn ($a, $b) => ($priority[$a] ?? 99) <=> ($priority[$b] ?? 99));
        // Imported named IDs may predate this installation's counters. Reserve their suffixes first.
        $reserve = function ($value) use (&$reserve) {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    if (is_string($key)) {
                        $reserve($key);
                    }
                    $reserve($item);
                }

                return;
            }
            if (! is_string($value)) {
                return;
            }
            if (preg_match_all('/(?<![a-z0-9_-])([a-z0-9_]{1,20})-([0-9]{3,15})(?![a-z0-9_-])/', $value, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $this->numbers[$match[1]] = max($this->numbers[$match[1]] ?? 0, (int) $match[2]);
                }
            }
        };
        foreach ($tables as $rows) {
            foreach ($rows as $row) {
                $reserve($row);
            }
        }
        // Discover definitions before references so names come from the actual object.
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $fallback = $stories[$row['story_id'] ?? ($table === 'stories' ? $row['id'] : 0)] ?? null;
                if (in_array($table, ['story_characters', 'video_generations'])) {
                    $this->remember($row['id'], $row['name'] ?? null, $fallback);
                }
                foreach ($row as $key => $value) {
                    if (is_string($value) && ! in_array($key, self::PRIVATE)) {
                        $json = json_decode($value, true);
                        if (is_array($json)) {
                            $this->definitions($json, $fallback, (string) ($row['story_id'] ?? ($table === 'stories' ? $row['id'] : '')));
                        }
                    }
                }
            }
        }
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $fallback = $stories[$row['story_id'] ?? ($table === 'stories' ? $row['id'] : 0)] ?? null;
                foreach ($row as $key => $value) {
                    if (! is_string($value) || in_array($key, self::PRIVATE)) {
                        continue;
                    }
                    if (in_array($key, ['visual_id', 'area_id'])) {
                        $this->remember($value, $row['name'] ?? null, $fallback);
                    }
                    $json = json_decode($value, true);
                    if (is_array($json)) {
                        $this->references($json, $row['name'] ?? null, $fallback);
                    }
                    $this->collectPaths(is_array($json) ? $json : [$key => $value], $row['custom_name'] ?? $row['name'] ?? $fallback, $fallback);
                }
            }
        }
        // Also cover UUID-named orphan files/folders in application-owned media roots.
        foreach (['stories', 'videos', 'imports'] as $root) {
            foreach (Storage::disk('local')->allFiles($root) as $file) {
                if (preg_match(self::UUID, $file)) {
                    $fallback = preg_match('#^stories/([0-9]+)/#', $file, $match) ? ($stories[$match[1]] ?? null) : null;
                    $this->file($file, null, $fallback);
                }
            }
        }
        $directories = [];
        foreach (['stories', 'videos', 'imports'] as $root) {
            foreach (Storage::disk('local')->allDirectories($root) as $directory) {
                if (! preg_match(self::UUID, $directory)) {
                    continue;
                }
                $this->safePath($directory);
                $fallback = preg_match('#^stories/([0-9]+)/#', $directory, $match) ? ($stories[$match[1]] ?? null) : null;
                $parts = explode('/', $directory);
                foreach ($parts as &$part) {
                    if (preg_match(self::UUID, $part)) {
                        $this->remember($part, null, $fallback);
                        $part = $this->mapping[$part];
                    }
                }unset($part);
                $destination = implode('/', $parts);
                if (Storage::disk('local')->exists($destination)) {
                    throw new \RuntimeException('Directory destination already exists: '.$destination);
                }
                $directories[$directory] = $destination;
            }
        }
        uksort($directories, fn ($a, $b) => strlen($a) <=> strlen($b));
        $changes = [];
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $after = $row;
                foreach ($row as $key => $value) {
                    if (! is_string($value) || in_array($key, self::PRIVATE)) {
                        continue;
                    }
                    $json = json_decode($value);
                    if (is_array($json) || is_object($json)) {
                        $next = $this->rewrite($json, (string) ($row['story_id'] ?? ($table === 'stories' ? $row['id'] : '')));
                        if ($next != $json) {
                            $after[$key] = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                        }
                    } else {
                        $after[$key] = $this->text($value);
                    }
                }
                if ($after !== $row) {
                    $changes[] = ['table' => $table, 'before' => $row, 'after' => $after];
                }
            }
        }

        $checksums = [];
        foreach ($this->paths as $old => $new) {
            $checksums[$old] = hash_file('sha256', Storage::disk('local')->path($old));
        }

        return ['version' => 1, 'created_at' => now()->toIso8601String(), 'mapping' => $this->mapping, 'flag_mapping' => $this->flagMaps, 'counters' => $this->numbers, 'files' => $this->paths, 'checksums' => $checksums, 'directories' => $directories, 'changes' => $changes];
    }

    private function allocate(?string $name, ?string $fallback): string
    {
        $prefix = NamedIds::prefix($name, $fallback);
        $number = ($this->numbers[$prefix] ?? 0) + 1;
        $this->numbers[$prefix] = $number;

        return $prefix.'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }

    private function remember(mixed $id, ?string $name, ?string $fallback): void
    {
        if (is_string($id) && preg_match(self::UUID, $id) && ! isset($this->mapping[$id])) {
            $this->mapping[$id] = $this->allocate($name, $fallback);
        }
    }

    private function definitions(array $node, ?string $fallback, string $scope): void
    {
        $name = $node['name'] ?? $node['label'] ?? $node['title'] ?? null;
        if (! is_string($name)) {
            $name = null;
        }
        if (isset($node['id'])) {
            $this->remember($node['id'] ?? null, $name, $fallback);
        }
        if (isset($node['key']) && is_string($node['key'])) {
            // Variables and custom appearance/category keys also get the same format.
            if (isset($node['initial']) && isset($node['label']) && ! preg_match('/^[a-z0-9_]{1,20}-[0-9]{3,15}$/D', $node['key'])) {
                $this->flagMaps[$scope][$node['key']] ??= $this->allocate($name, $fallback);
            } else {
                $this->remember($node['key'], $name, $fallback);
            }
        }
        foreach ($node as $key => $value) {
            if (in_array($key, self::PRIVATE, true)) {
                continue;
            }
            if (is_string($key) && preg_match(self::UUID, $key)) {
                $this->remember($key, is_string($value) ? $value : null, $fallback);
            }
            if (is_array($value)) {
                $this->definitions($value, $fallback, $scope);
            }
        }
    }

    private function references(array $node, ?string $name, ?string $fallback, string $parent = ''): void
    {
        $name = is_string($node['name'] ?? null) ? $node['name'] : (is_string($node['label'] ?? null) ? $node['label'] : $name);
        foreach ($node as $key => $value) {
            if (in_array($key, self::PRIVATE, true)) {
                continue;
            }
            if (is_array($value)) {
                $this->references($value, $name, $fallback, (string) $key);
            } elseif (is_string($value) && (str_ends_with((string) $key, '_id') || in_array($key, ['id', 'key', 'view_key'], true) || in_array($parent, ['required_items', 'object_ids', 'area_ids', 'hotspot_ids']))) {
                $this->remember($value, $name, $fallback);
            }
        }
    }

    private function collectPaths(array $node, ?string $name, ?string $fallback): void
    {
        foreach ($node as $key => $value) {
            if (in_array($key, self::PRIVATE, true)) {
                continue;
            }
            if (is_array($value)) {
                $this->collectPaths($value, is_string($node['name'] ?? null) ? $node['name'] : $name, $fallback);
            } elseif (is_string($value) && preg_match('#^(stories|videos|imports)/#', $value) && Storage::disk('local')->exists($value) && ! Storage::disk('local')->directoryExists($value)) {
                $this->file($value, $name, $fallback);
            }
        }
    }

    private function file(string $old, ?string $name, ?string $fallback): void
    {
        if (isset($this->paths[$old])) {
            return;
        }
        $this->safePath($old);
        $parts = explode('/', $old);
        $base = array_pop($parts);
        foreach ($parts as &$part) {
            if (preg_match(self::UUID, $part)) {
                $this->remember($part, $name, $fallback);
                $part = $this->mapping[$part];
            }
        }unset($part);
        $stem = pathinfo($base, PATHINFO_FILENAME);
        $extension = pathinfo($base, PATHINFO_EXTENSION);
        if (! preg_match('/^[a-z0-9_]{1,20}-[0-9]{3,15}$/D', $stem)) {
            do {
                $new = implode('/', $parts).'/'.$this->allocate($name, $fallback).($extension !== '' ? '.'.$extension : '');
            } while (Storage::disk('local')->exists($new) || in_array($new, $this->paths, true));
        } else {
            $new = implode('/', $parts).'/'.$base;
        }
        if ($new !== $old) {
            if (Storage::disk('local')->exists($new)) {
                throw new \RuntimeException('Destination exists: '.$new);
            }$this->paths[$old] = $new;
        }
    }

    private function text(string $value): string
    {
        if (isset($this->paths[$value])) {
            return $this->paths[$value];
        }
        if (isset($this->mapping[$value])) {
            return $this->mapping[$value];
        }
        // Historical review text and URLs can embed IDs; word boundaries avoid altering substrings in prose/flags.
        foreach ($this->paths as $old => $new) {
            $value = str_replace($old, $new, $value);
        }
        $value = preg_replace_callback(self::UUID, fn ($m) => $this->mapping[$m[0]] ?? $m[0], $value);

        return $value;
    }

    private function rewrite(array|\stdClass $node, string $scope, string $parent = ''): array|\stdClass
    {
        $object = is_object($node);
        $out = [];
        foreach ($node as $key => $value) {
            $newKey = is_string($key) ? ($this->mapping[$key] ?? $key) : $key;
            if (in_array($parent, ['flags', 'preview_flags'])) {
                $newKey = $this->flagMaps[$scope][$key] ?? $newKey;
            }
            if (is_string($value) && in_array($key, ['key', 'state_flag', 'collectible_flag'], true) && isset($this->flagMaps[$scope][$value])) {
                $value = $this->flagMaps[$scope][$value];
            }
            $out[$newKey] = in_array($key, self::PRIVATE, true) ? $value : ((is_array($value) || is_object($value)) ? $this->rewrite($value, $scope, (string) $key) : (is_string($value) ? $this->text($value) : $value));
        }

        return $object ? (object) $out : $out;
    }

    private function safePath(string $path): void
    {
        if (! preg_match('#^(stories|videos|imports)/#', $path) || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            throw new \RuntimeException('Unsafe media path: '.$path);
        }
        $root = realpath(Storage::disk('local')->path(''));
        $probe = Storage::disk('local')->path($path);
        while (! file_exists($probe)) {
            $next = dirname($probe);
            if ($next === $probe) {
                throw new \RuntimeException('Invalid media root');
            }$probe = $next;
        }
        $resolved = realpath($probe);
        if (! $root || ! $resolved || ($resolved !== $root && ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('Media path escapes storage root: '.$path);
        }
    }

    private function sameRow(array $current, array $expected): bool
    {
        if (array_keys($current) !== array_keys($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            $actual = $current[$key];
            if (is_string($value) && is_string($actual)) {
                $left = json_decode($value);
                $right = json_decode($actual);
                if ((is_array($left) || is_object($left)) && (is_array($right) || is_object($right))) {
                    if ($left != $right) {
                        return false;
                    }

                    continue;
                }
            }
            if ($actual != $value) {
                return false;
            }
        }

        return true;
    }

    public function apply(array $plan, bool $restore = false): void
    {
        $disk = Storage::disk('local');
        $copied = [];
        $createdDirectories = [];
        $directories = $restore ? array_flip($plan['directories'] ?? []) : ($plan['directories'] ?? []);
        $files = $restore ? array_flip($plan['files']) : $plan['files'];
        try {
            foreach ($directories as $old => $new) {
                $this->safePath($old);
                $this->safePath($new);
                if (! $disk->directoryExists($new)) {
                    if (! $disk->makeDirectory($new)) {
                        throw new \RuntimeException('Could not create directory: '.$new);
                    }
                    $createdDirectories[] = $new;
                }
            }
            foreach ($files as $old => $new) {
                $this->safePath($old);
                $this->safePath($new);
                if (! $disk->exists($old)) {
                    throw new \RuntimeException('Missing source file: '.$old);
                }
                $expectedHash = $plan['checksums'][$restore ? $new : $old] ?? null;
                if ($expectedHash && hash_file('sha256', $disk->path($old)) !== $expectedHash) {
                    throw new \RuntimeException('Source file changed since planning: '.$old);
                }
                if ($disk->exists($new)) {
                    if ($restore && hash_file('sha256', $disk->path($old)) === hash_file('sha256', $disk->path($new))) {
                        continue;
                    }
                    throw new \RuntimeException('Destination already exists: '.$new);
                }
                if (! $disk->copy($old, $new)) {
                    throw new \RuntimeException('Could not copy: '.$old);
                }
                $copied[] = $new;
                if (hash_file('sha256', $disk->path($old)) !== hash_file('sha256', $disk->path($new))) {
                    throw new \RuntimeException('Copy checksum mismatch: '.$old);
                }
            }
            DB::transaction(function () use ($plan, $restore) {
                foreach ($plan['changes'] as $change) {
                    $before = $change[$restore ? 'after' : 'before'];
                    $after = $change[$restore ? 'before' : 'after'];
                    $current = (array) DB::table($change['table'])->where('id', $before['id'])->lockForUpdate()->first();
                    if (! $this->sameRow($current, $before)) {
                        throw new \RuntimeException('Data changed since planning: '.$change['table'].' '.$before['id']);
                    }
                    DB::table($change['table'])->where('id', $before['id'])->update($after);
                }
                if (! $restore) {
                    foreach ($plan['counters'] as $prefix => $number) {
                        DB::table('named_id_counters')->insertOrIgnore(['prefix' => $prefix, 'highest_number' => 0]);
                        DB::table('named_id_counters')->where('prefix', $prefix)->where('highest_number', '<', $number)->update(['highest_number' => $number]);
                    }
                }
            });
        } catch (\Throwable $e) {
            foreach ($copied as $path) {
                $disk->delete($path);
            }
            foreach (array_reverse($createdDirectories) as $directory) {
                if ($disk->allFiles($directory) === []) {
                    $disk->deleteDirectory($directory);
                }
            }
            throw $e;
        }
        // Keep the backup journal; counters are never rolled back on restore.
        foreach ($files as $old => $new) {
            if (! $disk->delete($old)) {
                throw new \RuntimeException('Database converted, but old file cleanup failed: '.$old);
            }
            $parent = dirname($old);
            while (preg_match(self::UUID, basename($parent)) && $disk->allFiles($parent) === []) {
                $disk->deleteDirectory($parent);
                $parent = dirname($parent);
            }
        }
        foreach (array_reverse(array_keys($directories)) as $directory) {
            if ($disk->directoryExists($directory) && $disk->allFiles($directory) === []) {
                $disk->deleteDirectory($directory);
            }
        }
    }
}
