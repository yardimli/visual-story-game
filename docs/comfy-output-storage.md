# S3 and CloudFront for ComfyUI results

## What moves

- Reference images, character views and first/last frames remain in local application storage. The dev relay still sends input snapshots to Ubuntu over the existing authenticated API. Windows fetches them from the hub over the worker API and sends them to the local ComfyUI instance.
- Windows uploads only the selected final PNG or MP4 to S3. The worker sends the hub a completion message with a SHA-256 checksum.
- The Ubuntu hub downloads the output from CloudFront. For a dev job, the dev installation also downloads it directly from CloudFront after the hub reports completion. Each verifies the checksum and saves a local copy for the existing library, authenticated playback, thumbnails, archives and reuse as references.
- Existing outputs stay in place. Older workers and older hub-only results can finish through the previous API during rollout. The updated Windows worker requires S3 settings.

## Deployment order

Configure the bucket and distribution first. CloudFront must serve the bucket root, with no extra origin path for the configured folder. The Laravel servers must be able to GET the files over HTTPS without cookies or signed URLs. If the distribution is public, anyone with an output URL can access it. The worker does not set a public S3 ACL. Restrict its write access to the chosen prefix. S3 objects remain until removed by your retention policy. Keep them available until all relays have downloaded their copies.

### Ubuntu hub and local/test Laravel installations

Set these two values in each Laravel `.env`. Use the same folder on all machines. The URL contains the HTTPS hostname only.

```dotenv
AWS_BUCKET_FOLDER=comfyui/outputs
CLOUDFRONT_URL=https://example.cloudfront.net
```

No AWS keys are needed by Laravel for this transfer. Apply the migrations on both installations and restart queue workers.

```sh
php artisan optimize:clear
php artisan migrate --force
php artisan queue:restart
```

Allow time for the hub completion request to fetch the result. The CloudFront download timeout is 120 seconds. Retain upload limits for input snapshots. Output limits are 64 MiB per PNG and 512 MiB per MP4.

### Windows ComfyUI machine

Keep the existing worker API and ComfyUI settings. Add the following to `worker/.env`. Only the Laravel readers use the CloudFront URL. For temporary credentials also set `AWS_SESSION_TOKEN`.

```dotenv
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=
AWS_BUCKET_FOLDER=comfyui/outputs
CLOUDFRONT_URL=https://example.cloudfront.net
```

Use the bucket's actual region. Set the bucket name without a URL or folder. Update dependencies and restart the worker.

```powershell
worker\.venv\Scripts\python.exe -m pip install -r worker\requirements.txt
worker\.venv\Scripts\python.exe worker\video_worker.py
```

### Verify

Submit a small edit from the dev installation. Confirm that only the output appears at `comfyui/outputs/<sha256>.png` and both servers can retrieve `https://example.cloudfront.net/comfyui/outputs/<sha256>.png`. Repeat with an MP4. A temporary CloudFront failure after upload retries the completion message using the saved checksum. Check the folder, distribution access and hub logs if a job stays in uploading.
