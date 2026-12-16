# Lite-copy encode worker

`lite_worker.py` runs on a fast PC (`homepc`) and encodes lite copies for
media-watch-web. Once a minute it asks the site for a job, runs ffmpeg with the
arguments the site sent, reports progress every 30 seconds, and tells the site
when the file is written. The site checks the file and moves it next to the
original. When the PC is off or asleep the site notices within 5 minutes and,
after 3 minutes without the worker, encodes by itself.

The worker opens no port. It needs only outbound HTTPS to the site and
read/write access to the media share.

One file, Python 3.11 or newer, standard library only. The protocol is in
`../AGENTS/SPEC.md`, section "Lite copies".

## What it needs

| | |
|---|---|
| Python | 3.11+ (for `tomllib`). No packages to install. |
| ffmpeg | with `libx264` and the `zscale` and `tonemap` filters. Check: `ffmpeg -hide_banner -filters` lists `zscale` and `tonemap`. |
| Media share | the site's `media_base` (`/mnt/storage/Media` on the media host), readable and writable. The worker reads `Video/...` and writes only into `Video/.lite-tmp/`. |
| Token | `worker_token` from the site's `config.local.php`. Not the bot's token. |

## Settings

Copy `lite-worker.example.toml` to `lite-worker.toml` in the same folder (the
name is git-ignored) and fill in `server_url`, `token`, `media_root`. The other
keys have working defaults; the example file explains each.

Try it by hand first:

```
python lite_worker.py --once
```

`--once` takes at most one job and exits. With nothing in the queue it prints
that it started and exits with code 0. Without `--once` it runs until stopped.

## Windows: start at logon with Task Scheduler

1. Install Python 3.11+ and put the worker folder somewhere stable, for example
   `C:\Tools\lite-worker\` with `lite_worker.py` and `lite-worker.toml`.
2. In `lite-worker.toml`:

   ```toml
   media_root = '\\192.168.1.2\media'
   ffmpeg = 'C:\Users\<user>\AppData\Local\Microsoft\WinGet\Links\ffmpeg.exe'
   log_file = 'C:\Tools\lite-worker\lite-worker.log'
   ```

   Give the full path to `ffmpeg.exe`: a scheduled task does not always see the
   user's `Path`. Set `log_file`: a task started with `pythonw.exe` has no
   console.
3. Create the task (PowerShell, as the user who has access to the share):

   ```powershell
   $action  = New-ScheduledTaskAction -Execute "pythonw.exe" -Argument "C:\Tools\lite-worker\lite_worker.py" -WorkingDirectory "C:\Tools\lite-worker"
   $trigger = New-ScheduledTaskTrigger -AtLogOn -User $env:USERNAME
   $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1)
   Register-ScheduledTask -TaskName "media-watch lite worker" -Action $action -Trigger $trigger -Settings $settings
   ```

   `-ExecutionTimeLimit 0` matters: the default stops a task after 3 days.
   The task runs in the user's session, so the share is reached with the
   user's saved credentials. Open `\\192.168.1.2\media` once in Explorer and
   save the password if Windows asks.
4. Start it without logging off: `Start-ScheduledTask "media-watch lite worker"`.
   Stop it: `Stop-ScheduledTask "media-watch lite worker"`.

ffmpeg runs at below-normal priority, so the PC stays usable while it encodes.
Paths longer than 260 characters on the share have not been tried.

## Ubuntu: user unit and a mount of the share

Mount the share where the user can write. In `/etc/fstab` (one line):

```
//192.168.1.2/media  /mnt/media  cifs  credentials=/etc/samba/media.cred,uid=<user>,gid=<user>,file_mode=0664,dir_mode=0775,nofail,x-systemd.automount,_netdev  0  0
```

`/etc/samba/media.cred` holds `username=` and `password=` lines and is mode
600. Files written through the share belong to `www-data` on the media host
(the share forces that user), which is what the site expects.

`~/.config/systemd/user/lite-worker.service`:

```ini
[Unit]
Description=media-watch-web lite-copy encode worker
After=network-online.target

[Service]
ExecStart=/usr/bin/python3 %h/lite-worker/lite_worker.py
Restart=always
RestartSec=30

[Install]
WantedBy=default.target
```

```
systemctl --user daemon-reload
systemctl --user enable --now lite-worker.service
loginctl enable-linger "$USER"     # keep it running without an open session
journalctl --user -u lite-worker.service -f
```

Set `media_root = "/mnt/media"` in `lite-worker.toml`. The mount of the share
on Ubuntu has not been tried on `homepc`.

## What the log shows

```
worker homepc started, server https://v.wildcar.ru
job 3f9c2a7d1b604e58: Video/Movie/Film.2023.2160p.mkv
job 3f9c2a7d1b604e58 done in 2310 s
```

| Line | Meaning |
|---|---|
| `media root ... is not reachable, waiting` | the share is not mounted; no job is taken until it is |
| `cannot ask for a job: ...` | the site is unreachable or the token is wrong (`HTTP 401`); retried every `poll_seconds` |
| `job ... was taken away, stopped` | the site gave the job to someone else (the PC slept past the 5-minute lease, or the record was deleted); ffmpeg is stopped and the partial file removed |
| `job ...: ffmpeg exited N: ...` | reported to the site; after three failures the record is marked failed |
| `the site did not accept the file` | the site's check refused the result (wrong codec or length) |

Stopping the worker in the middle of a job stops ffmpeg and removes the partial
file. The job returns to the queue when its lease runs out.

## Safety

The worker starts only the program named in `ffmpeg`, with an argument list,
never through a shell. It refuses a job whose paths are absolute or contain
`..`, and one whose argument list does not name the input and the output
exactly once through `{in}` and `{out}`.

## Tests

```
python3 -m unittest discover -s worker -p 'test_*.py'
```

On Windows the command is `python` instead of `python3` (the `py` launcher is
not always on `Path`).

They run the worker against a fake site and a fake ffmpeg. The fake is a Python
script started through the interpreter that runs the tests, so it needs neither
a shebang line nor an executable bit. `tests/api_smoke.php`
in the repo root also runs the real worker against the real site code.
