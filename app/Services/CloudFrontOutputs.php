<?php

namespace App\Services;

use App\Models\VideoGeneration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudFrontOutputs
{
    public function download(VideoGeneration $job, string $sha256): void
    {
        $base = rtrim(trim((string) config('video.cloudfront_url')), '/');
        $folder = trim(trim((string) config('video.bucket_folder')), '/');
        if (!preg_match('~\Ahttps://[a-z0-9.-]+\z~i', $base)
            || !preg_match('~\A(?!\.{1,2}(?:/|$))[a-zA-Z0-9._ -]+(?:/(?!\.{1,2}(?:/|$))[a-zA-Z0-9._ -]+)*\z~', $folder)) {
            throw new RuntimeException('Configure CLOUDFRONT_URL as an HTTPS origin and AWS_BUCKET_FOLDER as a folder path.');
        }
        if (!preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException('Missing or invalid output checksum.');
        }

        $image = ComfyImages::model($job->engine);
        $limit = ($image ? 65536 : config('video.max_upload_kb')) * 1024;
        $url = $base.'/'.implode('/', array_map('rawurlencode', explode('/', $folder)))
            .'/'.$sha256.($image ? '.png' : '.mp4');
        $temp = tempnam(sys_get_temp_dir(), 'comfy-');
        if ($temp === false) throw new RuntimeException('Cannot create temporary output file.');

        try {
            // Use a fresh client. The relay's bearer token belongs only on hub requests.
            $response = Http::withoutRedirecting()->connectTimeout(10)->timeout(120)
                ->withOptions(['sink'=>$temp, 'progress'=>static function ($total, $downloaded) use ($limit) {
                    if (max($total, $downloaded) > $limit) {
                        throw new RuntimeException('CloudFront output exceeds the size limit.');
                    }
                }])->get($url);
            if (!$response->ok()) {
                throw new RuntimeException('CloudFront output unavailable (HTTP '.$response->status().').');
            }
            if (filesize($temp) > $limit || !hash_equals($sha256, hash_file('sha256', $temp))) {
                throw new RuntimeException('CloudFront output failed size or checksum verification.');
            }
            app(VideoFiles::class)->complete($job, $temp, true);
        } finally {
            @unlink($temp);
        }
    }
}
