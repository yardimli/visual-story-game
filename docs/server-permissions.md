# Shared runtime permissions on Ubuntu

The project does not track generated files in `storage`, `bootstrap/cache`, or `public/build`; only runtime `.gitignore` placeholders are tracked. `git pull` normally does not reset media permissions. `npm run build` writes `public/build`, not image storage. However, Artisan commands run during deployments, cron, and queue workers can create logs, caches and story directories with a different owner, group or umask.

The scheduler in `ubuntu`'s `crontab -e` runs as `ubuntu`. Confirm the actual PHP and queue identities before applying the example below:

```sh
ps -eo user,group,args | grep -E 'php-fpm|apache2|queue:work|schedule:work'
sudo systemctl cat YOUR_QUEUE_SERVICE
# If using Supervisor instead:
sudo supervisorctl status
```

The existing `ubuntu:www-data` ownership can be retained. `chmod 775` alone does not set the setgid bit, so future directories may get a different group. File mode `775` also adds unnecessary executable permission to images, logs and caches.

Use one shared group for `ubuntu`, the PHP worker user, and the queue worker user. The example assumes PHP uses `www-data` and queues use `ubuntu`; include any additional user shown by the checks. Root-owned PHP-FPM/Apache master processes are normal; use their request worker identity.

```sh
sudo usermod -aG www-data ubuntu
sudo apt-get install acl
# Replace /absolute/project/path with this checkout's real path.
sudo bash scripts/fix-runtime-permissions.sh /absolute/project/path www-data
```

This script changes only `storage` and `bootstrap/cache`. Directories get setgid and group write (`2770`), files get `0660`, and default ACLs carry group access into new files/directories. Existing owners are retained. It does not change `.env`, source files, uploads' paths, or `public/build`; do not make the whole repository web-writable. Redirected/symlinked runtime roots are rejected; shared-release deployments must apply equivalent settings to their explicitly chosen shared runtime paths.

Log out and SSH back in as `ubuntu`. Restart PHP-FPM/Apache and the actual queue service so they pick up group membership and updated code. For a systemd queue service, use `User=ubuntu`, `Group=www-data`, and `UMask=0007`. For Supervisor, use `user=ubuntu` and `umask=0007`. Then restart that service (not just a new shell).

Keep cron under `ubuntu`. For example, with actual project and PHP paths:

```cron
* * * * * umask 0007; cd /absolute/project/path && /usr/bin/php artisan schedule:run >> /absolute/project/path/storage/logs/scheduler.log 2>&1
```

The shell's umask matters for redirection because it happens before PHP starts. Application bootstrap also sets umask `0007` on Unix for web requests, Artisan, cron, and workers. Image operations create missing directories with shared-group modes, preserve existing directory permissions and ACLs, and perform a write/delete check before making paid AI calls. They do not call Flysystem mkdir on existing directories, because that operation attempts chmod even when group write access is already valid. They cannot repair another user's inaccessible parent directory or change OS group membership.

After deploying, verify **as both identities**, using an existing story ID:

```sh
sudo -u ubuntu php artisan images:check-storage STORY_ID
sudo -u www-data php artisan images:check-storage STORY_ID
# Also run as the queue worker user if different.
```

A failure prints the target paths and numeric owner/group/mode. Also inspect `namei -l /absolute/project/path/storage/app/stories` and `getfacl storage storage/app bootstrap/cache` if access still fails. Disk space, read-only mounts and exhausted inodes can also prevent directory creation; the log screenshot alone does not identify which server condition applies.

Run `git pull`, `npm ci`, `npm run build`, and deployment Artisan commands as `ubuntu`, without `sudo`. Public build assets must remain readable by the web server; leave the deployment shell's normal `0022` umask for npm builds. Use `sudo` only for the explicit permission setup and service administration above. Run `php artisan queue:restart` after code/config updates under your normal deploy user and ensure the process manager restarts workers.

Image retry now updates the same library record and retains its name, prompt/settings, references and category. Each attempt still gets a new accounting request and attempt key; retries can incur a new provider charge. Superseded queued jobs and failure callbacks cannot overwrite the new attempt.
