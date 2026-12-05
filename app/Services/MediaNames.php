<?php
namespace App\Services;

use App\Models\Asset;
use Illuminate\Database\Eloquent\Model;

class MediaNames
{
    public function assign(Model $media): void
    {
        $isAsset = $media instanceof Asset;
        $name = trim(($isAsset ? $media->custom_name : null) ?? $media->name ?? 'Untitled');
        $query = $media->newQuery()->where('story_id', $media->story_id);
        if ($media->exists) $query->where($media->getKeyName(), '!=', $media->getKey());
        $rows = $query->get($isAsset ? ['id', 'name', 'custom_name'] : ['name']);
        if ($isAsset) $rows = Asset::withGenerationNames($rows, $media->story_id);
        $used = $rows->pluck('name')->all();
        $unique = $this->unique($name, $used, $isAsset ? 255 : 160);
        $media->name = $unique;
        if ($isAsset && $media->custom_name !== null) $media->custom_name = $unique;
    }

    public function unique(string $name, array $used, int $limit = 255): string
    {
        $name = mb_substr($name, 0, $limit);
        if (!in_array($name, $used, true)) return $name;
        // Duplicating Castle-2 produces Castle-3, not Castle-2-2.
        $number = 2;
        $base = $name;
        if (preg_match('/^(.*)-([2-9][0-9]*|1[0-9]+)$/u', $name, $match) && strlen($match[2]) < 9) {
            $base = $match[1];
            $number = (int) $match[2] + 1;
        }
        for (; ; $number++) {
            $suffix = '-'.$number;
            $candidate = mb_substr($base, 0, $limit - strlen($suffix)).$suffix;
            if (!in_array($candidate, $used, true)) return $candidate;
        }
    }
}
