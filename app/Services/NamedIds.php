<?php

namespace App\Services;

use App\Models\Story;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Shared allocator. Counters are global because character/video primary keys are global. */
class NamedIds
{
    public static function prefix(?string $text = null, Story|string|null $fallback = null): string
    {
        $fallback = $fallback instanceof Story ? $fallback->title : $fallback;
        foreach ([$text, $fallback, now()->format('Ymd_His')] as $value) {
            $slug = trim(substr(Str::slug($value ?? '', '_'), 0, 20), '_');
            if ($slug !== '') {
                return $slug;
            }
        }
        throw new \LogicException('Could not make an ID prefix.');
    }

    public static function next(?string $text = null, Story|string|null $fallback = null): string
    {
        $prefix = self::prefix($text, $fallback);

        return DB::transaction(function () use ($prefix) {
            DB::table('named_id_counters')->insertOrIgnore(['prefix' => $prefix, 'highest_number' => 0]);
            $row = DB::table('named_id_counters')->where('prefix', $prefix)->lockForUpdate()->first();
            $number = $row->highest_number + 1;
            DB::table('named_id_counters')->where('prefix', $prefix)->update(['highest_number' => $number]);

            return $prefix.'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        }, 5);
    }

    public static function valid(string $id): bool
    {
        return Str::isUuid($id) || preg_match('/^[a-z0-9_]{1,20}-[0-9]{3,15}$/D', $id) === 1;
    }

    /** Reserve a new name, checking physical storage as well as the counter. */
    public static function path(string $directory, ?string $text = null, string $extension = '', Story|string|null $fallback = null, string $disk = 'local'): string
    {
        if (! preg_match('/^[a-zA-Z0-9]*$/D', $extension)) {
            throw new \InvalidArgumentException('Invalid extension');
        }
        do {
            $path = trim($directory, '/').'/'.self::next($text, $fallback).($extension !== '' ? '.'.$extension : '');
        } while (Storage::disk($disk)->exists($path));

        return $path;
    }
}
