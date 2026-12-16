#!/usr/bin/env python3
"""Encode worker for media-watch-web lite copies.

Asks the site for a job once a minute, runs the configured ffmpeg with the
argument list the site sent, reports progress, and tells the site when the
file is written. The site checks the result and moves it next to the
original; this program never decides what to encode or how.

One file, Python 3.11+, standard library only. Runs on Windows (reading the
media through the network share) and on Linux (through a mount of the same
share). See README.md in this folder.

    python lite_worker.py                     # settings from lite-worker.toml next to this file
    python lite_worker.py --config PATH
    python lite_worker.py --once              # take at most one job, then exit
"""

from __future__ import annotations

import argparse
import contextlib
import json
import logging
import os
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
import tomllib
import urllib.error
import urllib.request
from dataclasses import dataclass
from pathlib import Path
from typing import Any

log = logging.getLogger("lite-worker")

HEARTBEAT_SECONDS = 30.0
# How long to keep telling the site about a finished file when the network
# is down. Past the lease the site has given the job to someone else anyway.
COMPLETE_RETRY_SECONDS = 240.0


class JobLost(Exception):
    """The site no longer holds this job for us (HTTP 409): stop working on it."""


class ServerError(Exception):
    """The site answered with an unexpected status."""

    def __init__(self, status: int, body: str) -> None:
        super().__init__(f"HTTP {status}: {body[:300]}")
        self.status = status
        self.body = body


@dataclass(frozen=True)
class Settings:
    server_url: str
    token: str
    media_root: str
    ffmpeg: str = "ffmpeg"
    poll_seconds: float = 60.0
    worker_name: str = ""
    log_file: str = ""
    heartbeat_seconds: float = HEARTBEAT_SECONDS

    @staticmethod
    def load(path: Path) -> Settings:
        with path.open("rb") as fh:
            raw = tomllib.load(fh)
        missing = [key for key in ("server_url", "token", "media_root") if not str(raw.get(key, "")).strip()]
        if missing:
            raise ValueError(f"{path}: missing setting(s): {', '.join(missing)}")
        return Settings(
            server_url=str(raw["server_url"]).rstrip("/"),
            token=str(raw["token"]),
            media_root=str(raw["media_root"]),
            ffmpeg=str(raw.get("ffmpeg", "ffmpeg")),
            poll_seconds=max(1.0, float(raw.get("poll_seconds", 60))),
            worker_name=str(raw.get("worker_name", "")) or socket.gethostname(),
            log_file=str(raw.get("log_file", "")),
            heartbeat_seconds=max(0.2, float(raw.get("heartbeat_seconds", HEARTBEAT_SECONDS))),
        )


class Api:
    """The five calls of the lite queue, see AGENTS/SPEC.md of media-watch-web."""

    def __init__(self, settings: Settings) -> None:
        self._base = settings.server_url
        self._token = settings.token
        self._worker = settings.worker_name

    def claim(self) -> dict[str, Any] | None:
        status, body = self._post("/api/lite/claim", {"worker": self._worker, "encoders": ["libx264"]})
        if status == 204:
            return None
        job = json.loads(body)
        if not isinstance(job, dict):
            raise ServerError(status, body)
        return job

    def heartbeat(self, job_id: str, percent: float, fps: float) -> None:
        self._post(
            f"/api/lite/jobs/{job_id}/heartbeat",
            {"percent": round(percent, 1), "fps": round(fps, 1), "worker": self._worker},
        )

    def complete(self, job_id: str) -> None:
        # The site probes the whole file before it answers.
        self._post(f"/api/lite/jobs/{job_id}/complete", {}, timeout=300.0)

    def fail(self, job_id: str, error: str) -> None:
        self._post(f"/api/lite/jobs/{job_id}/fail", {"error": error[:2000]})

    def _post(self, path: str, payload: dict[str, Any], timeout: float = 30.0) -> tuple[int, str]:
        request = urllib.request.Request(
            self._base + path,
            data=json.dumps(payload).encode("utf-8"),
            method="POST",
            headers={
                "Authorization": f"Bearer {self._token}",
                "Content-Type": "application/json",
                "User-Agent": "media-watch-lite-worker",
            },
        )
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                return response.status, response.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as exc:
            body = exc.read().decode("utf-8", "replace")
            if exc.code == 409:
                raise JobLost(body) from exc
            raise ServerError(exc.code, body) from exc


def resolve_under(root: str, relative: str) -> Path:
    """Join a path the site sent onto the media root, refusing anything that
    would leave it. The site sends forward slashes whatever our platform is."""
    if not relative or relative.startswith(("/", "\\")) or ":" in relative.split("/")[0]:
        raise ValueError(f"path is not relative: {relative!r}")
    parts = relative.split("/")
    if any(part in ("", ".", "..") or "\\" in part for part in parts):
        raise ValueError(f"unsafe path: {relative!r}")
    return Path(root).joinpath(*parts)


def build_command(ffmpeg: str, argv: Any, source: Path, output: Path) -> list[str]:
    """ffmpeg command for a job. Only the configured program is started; the
    site's list supplies its arguments and must name the input and the output
    through the two placeholders, exactly once each."""
    if not isinstance(argv, list) or not all(isinstance(arg, str) for arg in argv):
        raise ValueError("argv must be a list of strings")
    if argv.count("{in}") != 1 or argv.count("{out}") != 1:
        raise ValueError("argv must contain {in} and {out} exactly once")
    filled = [str(source) if arg == "{in}" else str(output) if arg == "{out}" else arg for arg in argv]
    return [ffmpeg, *filled]


class Progress:
    """Reads ffmpeg's `-progress pipe:1` lines on a thread of its own."""

    def __init__(self, stream: Any, duration: float) -> None:
        self.percent = 0.0
        self.fps = 0.0
        self._duration = duration
        self._thread = threading.Thread(target=self._read, args=(stream,), daemon=True)
        self._thread.start()

    def _read(self, stream: Any) -> None:
        for raw in stream:
            key, _, value = raw.strip().partition("=")
            try:
                # `out_time_ms` is in microseconds as well, despite its name.
                if key in ("out_time_us", "out_time_ms") and self._duration > 0:
                    self.percent = min(100.0, int(value) / 1_000_000 / self._duration * 100)
                elif key == "fps":
                    self.fps = float(value)
            except ValueError:
                continue

    def join(self) -> None:
        self._thread.join(timeout=5)


class Worker:
    def __init__(self, settings: Settings, api: Api | None = None) -> None:
        self.settings = settings
        self.api = api or Api(settings)
        self._stop = threading.Event()
        self._process: subprocess.Popen[str] | None = None

    def stop(self) -> None:
        """Ask the loop to end; a running ffmpeg is stopped and its job is
        left to return to the queue when the lease runs out."""
        self._stop.set()

    def run(self, once: bool = False) -> int:
        log.info("worker %s started, server %s", self.settings.worker_name, self.settings.server_url)
        while not self._stop.is_set():
            job = self._next_job()
            if job is not None:
                self._run_job(job)
            if once:
                return 0
            if job is None:
                self._stop.wait(self.settings.poll_seconds)
        return 0

    def _next_job(self) -> dict[str, Any] | None:
        # Without the share there is nothing we could encode; do not take a
        # job only to give it back.
        if not os.path.isdir(self.settings.media_root):
            log.warning("media root %s is not reachable, waiting", self.settings.media_root)
            return None
        try:
            return self.api.claim()
        except (OSError, ServerError, JobLost, ValueError) as exc:
            log.warning("cannot ask for a job: %s", exc)
            return None

    def _run_job(self, job: dict[str, Any]) -> None:
        job_id = str(job.get("job_id", ""))
        try:
            source = resolve_under(self.settings.media_root, str(job.get("source", "")))
            output = resolve_under(self.settings.media_root, str(job.get("output", "")))
            command = build_command(self.settings.ffmpeg, job.get("argv"), source, output)
        except ValueError as exc:
            log.error("job %s refused: %s", job_id, exc)
            self._report_failure(job_id, f"worker refused the job: {exc}")
            return

        if not source.is_file():
            if not os.path.isdir(self.settings.media_root):
                # The share dropped right after the claim. Not the job's
                # fault: let the lease return it to the queue.
                log.warning("job %s: media root went away, leaving the job to its lease", job_id)
                return
            self._report_failure(job_id, f"source file not found: {job.get('source')}")
            return

        log.info("job %s: %s", job_id, job.get("source"))
        started = time.monotonic()
        try:
            output.parent.mkdir(parents=True, exist_ok=True)
            returncode, error_tail = self._encode(job_id, command, float(job.get("duration_seconds") or 0))
        except JobLost:
            log.warning("job %s was taken away, stopped", job_id)
            _remove(output)
            return
        except OSError as exc:
            _remove(output)
            self._report_failure(job_id, f"cannot run ffmpeg: {exc}")
            return

        if self._stop.is_set():
            _remove(output)
            log.info("job %s abandoned on shutdown", job_id)
            return
        if returncode != 0:
            _remove(output)
            log.error("job %s: ffmpeg exited %d: %s", job_id, returncode, error_tail)
            self._report_failure(job_id, f"ffmpeg rc={returncode}: {error_tail}")
            return
        self._report_done(job_id, output, time.monotonic() - started)

    def _encode(self, job_id: str, command: list[str], duration: float) -> tuple[int, str]:
        """Run ffmpeg to the end, sending a heartbeat every 30 seconds.
        Raises JobLost when the site says the job is no longer ours."""
        with tempfile.TemporaryFile(mode="w+", encoding="utf-8", errors="replace") as stderr:
            # A list, never a shell string: nothing in a job can become a command.
            process = subprocess.Popen(
                command,
                stdin=subprocess.DEVNULL,
                stdout=subprocess.PIPE,
                stderr=stderr,
                text=True,
                encoding="utf-8",
                errors="replace",
                **_low_priority(),
            )
            self._process = process
            progress = Progress(process.stdout, duration)
            next_beat = time.monotonic() + self.settings.heartbeat_seconds
            try:
                while process.poll() is None:
                    if self._stop.wait(0.2):
                        _terminate(process)
                        break
                    if time.monotonic() < next_beat:
                        continue
                    next_beat = time.monotonic() + self.settings.heartbeat_seconds
                    try:
                        self.api.heartbeat(job_id, progress.percent, progress.fps)
                    except JobLost:
                        _terminate(process)
                        raise
                    except (OSError, ServerError) as exc:
                        # The network may be back before the lease runs out.
                        log.warning("job %s: heartbeat failed: %s", job_id, exc)
            finally:
                if process.poll() is None:
                    _terminate(process)
                self._process = None
                progress.join()
            stderr.seek(0)
            lines = [line.strip() for line in stderr.read().splitlines() if line.strip()]
            return process.returncode, " | ".join(lines[-6:])

    def _report_done(self, job_id: str, output: Path, seconds: float) -> None:
        deadline = time.monotonic() + COMPLETE_RETRY_SECONDS
        while True:
            try:
                self.api.complete(job_id)
                log.info("job %s done in %.0f s", job_id, seconds)
                return
            except JobLost:
                log.warning("job %s: finished, but the job had been taken away", job_id)
                _remove(output)
                return
            except ServerError as exc:
                # 422: the site refused the file and removed it itself.
                log.error("job %s: the site did not accept the file: %s", job_id, exc)
                _remove(output)
                return
            except OSError as exc:
                if time.monotonic() >= deadline or self._stop.wait(10):
                    log.error("job %s: cannot report completion: %s", job_id, exc)
                    return
                log.warning("job %s: cannot report completion yet: %s", job_id, exc)

    def _report_failure(self, job_id: str, error: str) -> None:
        if not job_id:
            return
        try:
            self.api.fail(job_id, error)
        except (OSError, ServerError, JobLost) as exc:
            log.warning("job %s: cannot report the failure: %s", job_id, exc)


def _low_priority() -> dict[str, Any]:
    """Popen options that keep the PC usable while it encodes."""
    if sys.platform == "win32":
        return {"creationflags": subprocess.BELOW_NORMAL_PRIORITY_CLASS | subprocess.CREATE_NO_WINDOW}
    return {"preexec_fn": lambda: os.nice(10)}


def _terminate(process: subprocess.Popen[str]) -> None:
    process.terminate()
    try:
        process.wait(timeout=10)
    except subprocess.TimeoutExpired:
        process.kill()
        process.wait(timeout=10)


def _remove(path: Path) -> None:
    with contextlib.suppress(OSError):
        path.unlink()


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Encode worker for media-watch-web lite copies.")
    parser.add_argument("--config", type=Path, default=Path(__file__).with_name("lite-worker.toml"))
    parser.add_argument("--once", action="store_true", help="take at most one job, then exit")
    args = parser.parse_args(argv)

    try:
        settings = Settings.load(args.config)
    except (OSError, ValueError, tomllib.TOMLDecodeError) as exc:
        print(f"lite-worker: {exc}", file=sys.stderr)
        return 2

    handlers: list[logging.Handler] = [logging.StreamHandler()]
    if settings.log_file:
        handlers = [logging.FileHandler(settings.log_file, encoding="utf-8")]
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", handlers=handlers)

    worker = Worker(settings)
    for name in ("SIGINT", "SIGTERM", "SIGBREAK"):
        if hasattr(signal, name):
            signal.signal(getattr(signal, name), lambda *_: worker.stop())
    return worker.run(once=args.once)


if __name__ == "__main__":
    sys.exit(main())
