#!/usr/bin/env bash
set -euo pipefail
# Run as an administrator after adding ALL runtime users to the chosen group.
if [[ $# -ne 2 ]]; then
    echo "Usage: sudo bash scripts/fix-runtime-permissions.sh /absolute/project/path shared-group" >&2
    exit 2
fi
project=$(realpath -- "$1")
group=$2
[[ "$project" != / && -f "$project/artisan" && -f "$project/bootstrap/app.php" ]] || { echo "Not a Laravel project" >&2; exit 2; }
getent group "$group" >/dev/null || { echo "Shared group does not exist: $group" >&2; exit 2; }
command -v setfacl >/dev/null || { echo "Install the Ubuntu acl package first: sudo apt-get install acl" >&2; exit 2; }
# Check every target before modifying anything. Symlinked shared deployments need
# their shared paths configured explicitly by the operator, not followed implicitly.
for relative in storage bootstrap/cache; do
    target=$(realpath -m -- "$project/$relative")
    [[ "$target" == "$project/$relative" && ! -L "$project/$relative" ]] || { echo "Refusing redirected runtime path: $relative" >&2; exit 2; }
    if [[ -d "$target" ]] && [[ -n $(find -P "$target" -xdev -type l -print -quit) ]]; then
        echo "Refusing runtime tree containing symlinks: $target; configure shared paths explicitly." >&2
        exit 2
    fi
done
mkdir -p -- "$project/storage/app" "$project/storage/framework/cache/data" "$project/storage/framework/sessions" "$project/storage/framework/views" "$project/storage/logs" "$project/bootstrap/cache"
for relative in storage bootstrap/cache; do
    target="$project/$relative"
    echo "Applying shared group $group to $target (regular files/directories only)"
    find -P "$target" -xdev -type d -exec chgrp -- "$group" {} + -exec chmod 2770 {} +
    find -P "$target" -xdev -type f -exec chgrp -- "$group" {} + -exec chmod 0660 {} +
    find -P "$target" -xdev -type d -exec setfacl -m g::rwx,m::rwx,o::---,d:u::rwx,d:g::rwx,d:m::rwx,d:o::--- -- {} +
    find -P "$target" -xdev -type f -exec setfacl -m g::rw,m::rw,o::--- -- {} +
done
echo "Done. Restart PHP/web and queue services; log in again so new group memberships take effect."
echo "Run images:check-storage STORY_ID as each runtime user to verify."
