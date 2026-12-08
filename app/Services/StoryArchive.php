<?php

namespace App\Services;

use App\Models\{Story, User};
use Illuminate\Support\Facades\{DB, Schema, Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class StoryArchive
{
    public const FORMAT_VERSION = 1;

    // Dependency order also keeps foreign keys enabled throughout import.
    private const TABLES = ['stories', 'story_pages', 'assets', 'story_sounds', 'llm_requests',
        'image_generations', 'audio_generations', 'video_generations', 'scene_extractions',
        'container_plans', 'story_characters', 'chat_messages', 'story_revisions', 'audio_searches'];

    private const PRIVATE_FIELDS = ['user_id', 'public_play_token', 'origin_token_id', 'origin_job_id',
        'worker_token_id', 'worker_id', 'claim_key', 'remote_id', 'prompt_id', 'heartbeat_at'];

    public function export(Story $story): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vsg-');
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) $this->fail('Could not create the archive.');
            $manifest = DB::transaction(function () use ($story, $zip) {
                Story::whereKey($story->id)->lockForUpdate()->firstOrFail();
                $tables = [];
                foreach (self::TABLES as $table) {
                    $tables[$table] = DB::table($table)->where($table === 'stories' ? 'id' : 'story_id', $story->id)
                        ->orderBy('id')->get()->map(fn ($row) => $this->decode((array) $row))->all();
                }
                $media = [];
                $paths = [];
                foreach ($tables as $table => &$rows) {
                    foreach ($rows as &$row) {
                        foreach (self::PRIVATE_FIELDS as $field) unset($row[$field]);
                        $row = $this->packMedia($this->portable($row), $zip, $media, $paths);
                    }
                    unset($row);
                }
                unset($rows);

                return ['format' => 'visual-story-game', 'format_version' => self::FORMAT_VERSION,
                    'app_version' => config('archive.app_version'), 'exported_at' => now()->toIso8601String(),
                    'tables' => $tables, 'media' => $media];
            });
            $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($json) > config('archive.max_manifest_bytes')
                || strlen($json) + array_sum(array_column($manifest['media'], 'bytes')) > config('archive.max_unpacked_bytes')
                || count($manifest['media']) + 1 > config('archive.max_entries')) $this->fail('This game exceeds the configured archive limits.');
            $zip->addFromString('manifest.json', $json);
            if (! $zip->close()) $this->fail('Could not finish the archive.');
            if (filesize($path) > config('archive.max_upload_kb') * 1024) $this->fail('This game exceeds the configured archive upload limit.');
            return $path;
        } catch (\Throwable $e) {
            if ($zip->status === ZipArchive::ER_OK) { try { $zip->close(); } catch (\Throwable) {} }
            @unlink($path);
            throw $e;
        }
    }

    public function import(string $path, User $user): Story
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) $this->fail('Choose a valid game ZIP archive.');
        $directory = null;
        try {
            $manifest = $this->readManifest($zip);
            $importTitle=$manifest['tables']['stories'][0]['title']??null;
            $directory=NamedIds::path('imports',$importTitle);
            $mediaNames=[];
            foreach($manifest['tables'] as $rows)foreach($rows as $row)if(isset($row['path']))$mediaNames[$row['path']]=$row['name']??$importTitle;
            $mediaPaths = [];
            foreach ($manifest['media'] as $entry => $metadata) {
                if (!is_string($entry) || !preg_match('#^media/[a-f0-9]{64}$#D', $entry)
                    || !is_array($metadata) || !isset($metadata['sha256'], $metadata['bytes'])
                    || $metadata['sha256'] !== basename($entry)) $this->fail('Invalid media manifest.');
                $stat = $zip->statName($entry);
                if (!$stat || $stat['size'] !== $metadata['bytes']) $this->fail('Archive media is missing or damaged.');
                $stream = $zip->getStream($entry);
                if (!$stream) $this->fail('Could not read archive media.');
                $destination = NamedIds::path($directory,$mediaNames[$entry]??null,'',$importTitle);
                try {
                    if (!Storage::disk('local')->put($destination, $stream)) $this->fail('Could not store imported media.');
                } finally { fclose($stream); }
                if (hash_file('sha256', Storage::disk('local')->path($destination)) !== $metadata['sha256'])
                    $this->fail('Archive media checksum failed.');
                $mediaPaths[$entry] = $destination;
            }

            return DB::transaction(function () use ($manifest, $mediaPaths, $user) {
                $maps = [];
                $saved = [];
                foreach (self::TABLES as $table) {
                    $columns = array_flip(Schema::getColumnListing($table));
                    foreach ($manifest['tables'][$table] as $original) {
                        if (!is_array($original) || !isset($original['id']) || !is_scalar($original['id'])
                            || isset($maps[$table][$original['id']])) $this->fail('Invalid or duplicate record ID.');
                        $row = $this->portable(array_intersect_key($original, $columns));
                        foreach (self::PRIVATE_FIELDS as $field) unset($row[$field]);
                        unset($row['id']);
                        $row = $this->unpackMedia($row, $mediaPaths);
                        if ($table === 'video_generations') {
                            foreach (array_filter(array_merge([$row['first_path'] ?? null, $row['last_path'] ?? null], $row['reference_paths'] ?? [])) as $frame) {
                                $info = @getimagesize(Storage::disk('local')->path($frame));
                                if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp']))
                                    $this->fail('Invalid video reference image.');
                            }
                        }
                        if ($table === 'story_revisions') $row['snapshot'] = $this->revisionSnapshot($row['snapshot'] ?? []);
                        if (in_array($table, ['assets', 'story_sounds']) && !preg_match('#^(image/(png|jpeg|webp|gif|avif)|audio/[a-z0-9.+-]+|video/mp4)$#iD', $row['mime'] ?? ''))
                            $this->fail('Unsupported media type in archive.');
                        if (isset($columns['user_id'])) $row['user_id'] = $user->id;
                        if ($table !== 'stories') $row['story_id'] = array_values($maps['stories'])[0];
                        if (isset($row['request_key'])) $row['request_key'] = (string) Str::uuid();
                        if ($table === 'llm_requests') {
                            $row['funding'] = 'imported';
                            $row['reserved'] = 0;
                        }
                        if (in_array($table, ['image_generations', 'audio_generations', 'video_generations'])
                            && !in_array($row['status'] ?? '', ['completed', 'failed', 'draft'])) {
                            $row['status'] = 'failed';
                            $row['error'] = 'Generation was in progress at export. Start a new request to continue.';
                        }
                        if (($row['response_status'] ?? '') === 'running') {
                            $row['response_status'] = 'failed';
                            $row['response_error'] = 'Response was in progress at export.';
                        }
                        // Insert relational dependencies now; rewrite JSON after every ID is allocated.
                        $insert = $row;
                        foreach (['story_page_id', 'llm_request_id', 'sound_id', 'source_asset_id', 'extraction_id'] as $key) {
                            if (isset($insert[$key])) $insert[$key] = $this->remap($insert[$key], $key, $maps);
                        }
                        if ($table === 'stories') $insert['cover_asset_id'] = null;
                        if (in_array($table, ['video_generations', 'story_characters'])) {
                            $id = \App\Services\NamedIds::next($row['name']??null,$row['title']??null);
                            DB::table($table)->insert($this->encode(['id' => $id] + $insert));
                        } else {
                            $id = DB::table($table)->insertGetId($this->encode($insert));
                        }
                        $maps[$table][$original['id']] = $id;
                        $saved[$table][] = [$id, $row];
                    }
                }
                foreach ($saved as $table => $rows) foreach ($rows as [$id, $row]) {
                    $owner = $row['user_id'] ?? null;
                    unset($row['user_id'], $row['story_id']);
                    $row = $this->remap($row, '', $maps);
                    if ($owner !== null) $row['user_id'] = $owner;
                    if ($table !== 'stories') $row['story_id'] = array_values($maps['stories'])[0];
                    DB::table($table)->where('id', $id)->update($this->encode($row));
                }
                return Story::findOrFail(array_values($maps['stories'])[0]);
            });
        } catch (\Throwable $e) {
            if($directory)Storage::disk('local')->deleteDirectory($directory);
            if ($e instanceof ValidationException) throw $e;
            if ($e instanceof \Illuminate\Database\QueryException || $e instanceof \JsonException || $e instanceof \TypeError)
                $this->fail('The archive contains invalid story data. Nothing was imported.');
            throw $e;
        } finally { $zip->close(); }
    }

    private function readManifest(ZipArchive $zip): array
    {
        if ($zip->numFiles > config('archive.max_entries')) $this->fail('The archive contains too many files.');
        $total = 0;
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = $stat['name'];
            if (isset($names[$name]) || ($name !== 'manifest.json' && !preg_match('#^media/[a-f0-9]{64}$#D', $name)))
                $this->fail('Unexpected or unsafe archive entry.');
            $names[$name] = true;
            $total += $stat['size'];
            if ($total > config('archive.max_unpacked_bytes')) $this->fail('The unpacked archive is too large.');
        }
        $stat = $zip->statName('manifest.json');
        if (!$stat || $stat['size'] > config('archive.max_manifest_bytes')) $this->fail('Missing or oversized game manifest.');
        $manifest = json_decode($zip->getFromName('manifest.json'), true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== 'visual-story-game'
            || !is_string($manifest['app_version'] ?? null)) $this->fail('This is not a Visual Story Game archive.');
        $manifest = $this->upgrade($manifest);
        if (!is_array($manifest['tables'] ?? null) || !is_array($manifest['media'] ?? null)) $this->fail('Invalid game manifest.');
        foreach (self::TABLES as $table) {
            if (!isset($manifest['tables'][$table]) || !is_array($manifest['tables'][$table])
                || !array_is_list($manifest['tables'][$table])) $this->fail('Missing story data: '.$table.'.');
        }
        if (count($manifest['tables']['stories']) !== 1 || !$manifest['tables']['story_pages']) $this->fail('The archive must contain one story with pages.');
        return $manifest;
    }

    // Add sequential, pure manifest migrations here when the archive schema changes.
    private function upgrade(array $manifest): array
    {
        if (($manifest['format_version'] ?? null) !== self::FORMAT_VERSION)
            $this->fail('Unsupported archive version. Update the app to import this archive.');
        return $manifest;
    }

    private function pathKey(string $key): bool
    {
        return in_array($key, ['path', 'first_path', 'last_path', 'output_path', 'reference_paths']);
    }

    private function packMedia(mixed $value, ZipArchive $zip, array &$media, array &$paths, string $key = ''): mixed
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) $value[$k] = $this->packMedia($v, $zip, $media, $paths, is_int($k) ? $key : (string) $k);
            return $value;
        }
        if (!$value || !$this->pathKey($key)) return $value;
        if (!is_string($value)) $this->fail('Invalid media path.');
        if (isset($paths[$value])) return $paths[$value];
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $source = realpath($disk->path($value));
        if (!$source || !is_file($source) || !str_starts_with($source, $root.DIRECTORY_SEPARATOR))
            $this->fail('A media file is missing. Restore the file before exporting: '.basename($value));
        $hash = hash_file('sha256', $source);
        $entry = 'media/'.$hash;
        if (!isset($media[$entry])) {
            $media[$entry] = ['sha256' => $hash, 'bytes' => filesize($source)];
            if (!$zip->addFile($source, $entry)) $this->fail('Could not add media to the archive.');
        }
        return $paths[$value] = $entry;
    }

    private function unpackMedia(mixed $value, array $paths, string $key = ''): mixed
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) $value[$k] = $this->unpackMedia($v, $paths, is_int($k) ? $key : (string) $k);
        } elseif ($value && $this->pathKey($key)) {
            if (!is_string($value) || !isset($paths[$value])) $this->fail('A media reference is missing from the archive.');
            return $paths[$value];
        }
        return $value;
    }

    private function remap(mixed $value, string $key, array $maps): mixed
    {
        $table = match (true) {
            $key === 'story_id' => 'stories',
            str_ends_with($key, 'page_id') => 'story_pages',
            str_ends_with($key, 'asset_id'), in_array($key, ['asset_ids', 'reference_asset_ids', 'references', 'extra_references', 'background_references', 'selected_reference_ids', 'recent_image_ids']) => 'assets',
            str_ends_with($key, 'sound_id'), in_array($key, ['music_id', 'click', 'action']) => 'story_sounds',
            str_ends_with($key, 'video_id') => 'video_generations',
            in_array($key, ['image_id', 'draft_id', 'image_generation_id', 'image_order', 'versions']) => 'image_generations',
            $key === 'llm_request_id' => 'llm_requests',
            in_array($key, ['extraction_id', 'update_plan_id']) => 'scene_extractions',
            $key === 'container_plan_id' => 'container_plans',
            $key === 'character_id' => 'story_characters',
            default => null,
        };
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $collectionTable = match ($key) {
                    'pages', 'scene_directory', 'neighbor_pages' => 'story_pages',
                    'references', 'assets', 'recent_images' => 'assets',
                    'characters' => 'story_characters',
                    'sounds' => 'story_sounds',
                    'video_jobs' => 'video_generations',
                    'image_jobs' => 'image_generations',
                    default => null,
                };
                // Snapshot/context collections and editor-action targets use shorter keys.
                if ($k === 'id' && $collectionTable) {
                    $value[$k] = is_scalar($v) ? ($maps[$collectionTable][$v] ?? null) : null;
                } elseif ($key === 'targets') {
                    $targetKey = ['page' => 'page_id', 'image' => 'image_id', 'asset' => 'asset_id',
                        'sound' => 'sound_id', 'video' => 'video_id', 'character' => 'character_id',
                        'plan' => 'container_plan_id', 'extraction' => 'extraction_id'][$k] ?? (string) $k;
                    $value[$k] = $this->remap($v, $targetKey, $maps);
                } else {
                    $value[$k] = $this->remap($v, is_int($k) ? $key : (string) $k, $maps);
                }
            }
            return $value;
        }
        if ($table && $value !== null && $value !== '' && $value !== 'silent') {
            if (isset($maps[$table][$value])) return $maps[$table][$value];
            // Historical references to deleted records must never point at another user's records.
            if (is_numeric($value) || \App\Services\NamedIds::valid((string) $value)) return null;
        }
        return $value;
    }

    private function decode(array $row): array
    {
        foreach ($row as $key => $value) {
            if (is_string($value) && in_array(substr($value, 0, 1), ['{', '['])) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) $row[$key] = $decoded;
            }
        }
        return $row;
    }

    private function portable(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (in_array($key, self::PRIVATE_FIELDS, true)
                    || preg_match('/^(authorization|api_key|openrouter_key|password|token_hash)$/i', (string) $key)) {
                    unset($value[$key]);
                } else {
                    $value[$key] = $this->portable($item);
                }
            }
        } elseif (is_string($value)) {
            $value = preg_replace('/\bsk-(?:or-)?[a-zA-Z0-9_-]+|Bearer\s+[^\s"<>]+/i', '[redacted]', $value);
        }
        return $value;
    }

    private function revisionSnapshot(array $snapshot): array
    {
        $storyFields = ['dialog_settings','ui_theme', 'cover_asset_id', 'title', 'premise', 'genre', 'language', 'style', 'bible',
            'llm_model', 'image_model', 'inventory_document', 'game_flags', 'gameplay_messages',
            'unavailable_text', 'unavailable_timeout_ms', 'cursor_tooltips'];
        $pageFields = ['id', 'position', 'title', 'narrative', 'interaction_plan', 'narrative_delta',
            'interaction_plan_delta', 'visual_document', 'visual_revision', 'completion'];
        return ['story' => array_intersect_key($snapshot['story'] ?? [], array_flip($storyFields)),
            'pages' => array_map(fn ($page) => array_intersect_key($page, array_flip($pageFields)), $snapshot['pages'] ?? [])];
    }

    private function encode(array $row): array
    {
        foreach ($row as $key => $value) if (is_array($value)) $row[$key] = json_encode($value, JSON_THROW_ON_ERROR);
        return $row;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['archive' => $message]);
    }
}
