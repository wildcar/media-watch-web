# Deployment

Target host assumptions:

* Apache is already installed
* PHP ≥ 8.1 is already installed
* the host already sees the final media files on local disk
* public hostname: `v.sitename.org`
* deploy user: `www-data`

## PHP extensions

The application uses PDO + SQLite for the metadata registry, plus the
standard `finfo` and `json` extensions. On a clean Ubuntu/Debian box
with `php8.3-cli` installed, install the SQLite extension explicitly —
it is **not** part of the base php package and a missing driver shows
up only as a `500 Internal Server Error` with an empty body and a
`PDOException: could not find driver` line in the Apache error log.

    sudo apt install php8.3-sqlite3
    sudo systemctl reload apache2  # or: sudo systemctl reload php8.3-fpm

Adjust `8.3` to whatever PHP major.minor version your host runs
(`php -v`). Verify with:

    php -m | grep -i sqlite
    # → pdo_sqlite
    # → sqlite3

## Suggested layout

    /opt/media-watch-web/                  # git checkout
    /opt/media-watch-web/public/           # Apache DocumentRoot
    /opt/media-watch-web/var/              # SQLite + runtime state

## Apache modules

    sudo a2enmod rewrite headers mime
    sudo systemctl reload apache2

## Install the site

    sudo mkdir -p /opt/media-watch-web
    sudo chown -R www-data:www-data /opt/media-watch-web

    sudo -u www-data git clone <repo-url> /opt/media-watch-web
    cd /opt/media-watch-web

    sudo -u www-data cp config.local.php.example config.local.php

Edit `config.local.php` and set:

* `base_url` → `https://v.sitename.org`
* `db_path` → `/opt/media-watch-web/var/media-watch.sqlite`
* `media_roots` → absolute movie / series roots on this host

Prepare the writable runtime directory:

    sudo install -d -m 0755 -o www-data -g www-data /opt/media-watch-web/var

Install the vhost:

    sudo cp /opt/media-watch-web/deploy/apache-vhost.conf /etc/apache2/sites-available/media-watch-web.conf
    sudo a2ensite media-watch-web.conf
    sudo systemctl reload apache2

## TLS

This repository ships only the vhost skeleton. Attach your existing TLS termination or issue a certificate for `v.sitename.org`, for example with Certbot:

    sudo certbot --apache -d v.sitename.org

## Registering Content

The web app does not discover files by itself; another local automation step must register them:

    sudo -u www-data php /opt/media-watch-web/bin/register.php \
      --id=my-id \
      --file=/mnt/storage/Media/Video/Movie/Example/example.mkv \
      --title="Example" \
      --description="Example description" \
      --poster-url="https://image.tmdb.org/t/p/w500/abc.jpg" \
      --kind=movie

Expected public URLs:

* `https://v.sitename.org/watch/<id>`
* `https://v.sitename.org/stream/<id>`

## Lite copies

Lite copies are off after a `git pull`: the site keeps working as before until
`lite_enabled` is set. Commands below are for the media host and can be pasted
as they are. Background: `AGENTS/SPEC.md`, "Lite copies".

### 1. Update the code, install the timer

    sudo -u www-data git -C /opt/media-watch-web pull --ff-only
    sudo cp /opt/media-watch-web/deploy/media-watch-lite.service /opt/media-watch-web/deploy/media-watch-lite.timer /etc/systemd/system/
    sudo systemctl daemon-reload
    sudo systemctl enable --now media-watch-lite.timer

With the switch off the timer only does housekeeping and exits within a second.
Check a run:

    sudo systemctl start media-watch-lite.service
    sudo journalctl -u media-watch-lite.service -n 5 --no-pager

### 2. Prepare the folders

The temporary folder for unfinished copies (same disk as the media, outside
every Plex library):

    sudo install -d -m 2775 -o www-data -g www-data /mnt/storage/Media/Video/.lite-tmp

`www-data` must be able to write next to the originals. Each line prints the
folder name only when it is NOT writable:

    for d in /mnt/storage/Media/Video/Movie /mnt/storage/Media/Video/Series /mnt/storage/Media/Video/Cartoon /mnt/storage/Media/Video/Clip; do sudo -u www-data test -w "$d" || echo "not writable: $d"; done

The check covers the top folders. A release folder that `www-data` cannot write
to shows up later as a record with the reason `not_writable:`.

Hide lite copies from the Plex library that does not match titles:

    printf '*.lite.mp4\n' | sudo tee /mnt/storage/Media/Video/Clip/.plexignore

Do the same in `Movie`, `Series` and `Cartoon` only if Plex turned out not to
merge `Name.mkv` and `Name.lite.mp4` into one item.

### 3. Settings

Make a token for the worker:

    php -r 'echo bin2hex(random_bytes(32)), "\n";'

In `/opt/media-watch-web/config.local.php` add (see
`config.local.php.example` for every key):

    'worker_token' => '<the token>',
    'media_base' => '/mnt/storage/Media',
    'lite_enabled' => true,

`media_roots` must list every folder records live in (`Movie`, `Series`,
`Cartoon`, `Clip`): orphan lite copies are searched for there. PHP-FPM picks the
change up without a restart. Check:

    curl -sS -H "Authorization: Bearer <the bot's api_token>" https://v.wildcar.ru/api/lite/status

`"enabled": true` means the switch is on. The worker is set up as described in
`worker/README.md`; once it runs, `worker.seconds_ago` stays under a minute.

### 4. Existing records

    sudo -u www-data /usr/bin/php /opt/media-watch-web/bin/backfill-lite.php --dry-run
    sudo -u www-data /usr/bin/php /opt/media-watch-web/bin/backfill-lite.php

The dry run lists what each record needs and changes nothing. The real run
starts the fast copies in the background and queues the encodes behind any new
download. A share file is deleted when its record's lite copy is ready. Watch
the queue with the `curl` above; rerun with `--retry-failed` to give failed
records another go.

### Switching off

Set `'lite_enabled' => false`. No new job is created or handed out; an encode
that is already running is finished and accepted; finished lite copies keep
playing. New registrations go to `Share/` again.
To stop the server from encoding by itself but keep the worker:
`'lite_local_enabled' => false`.

