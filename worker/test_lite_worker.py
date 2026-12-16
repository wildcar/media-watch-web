"""Tests for lite_worker.py against a fake site and a fake ffmpeg.

python3 -m unittest discover -s worker -p 'test_*.py'
"""

from __future__ import annotations

import json
import sys
import tempfile
import threading
import unittest
import unittest.mock
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any

sys.path.insert(0, str(Path(__file__).parent))

import lite_worker
from lite_worker import Api, Settings, Worker, build_command, resolve_under

# A Python script standing in for ffmpeg. It is started as `python <script>`,
# never as a program of its own: Windows has no shebang lines and no
# executable bit, so a script file cannot be launched there directly.
FAKE_FFMPEG = """
import signal, sys, time
out = sys.argv[-1]
mode = open(sys.argv[sys.argv.index("-i") + 1]).read().strip()
signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
open(out, "w").write("encoded")
if mode == "fail":
    print("boom: invalid data", file=sys.stderr)
    sys.exit(1)
for step in range(1, 11 if mode == "slow" else 3):
    print(f"out_time_us={step * 1000000}\\nfps=25.0\\nprogress=continue", flush=True)
    time.sleep(0.1 if mode == "slow" else 0.01)
"""


class FakeSite:
    """Stands in for media-watch-web: hands out queued jobs, records calls."""

    def __init__(self) -> None:
        self.jobs: list[dict[str, Any]] = []
        self.calls: list[tuple[str, dict[str, Any]]] = []
        self.heartbeat_status = 200
        self.complete_status = 200
        self.tokens: list[str] = []
        site = self

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self) -> None:
                length = int(self.headers.get("Content-Length") or 0)
                body = json.loads(self.rfile.read(length) or b"{}")
                site.tokens.append(self.headers.get("Authorization", ""))
                site.calls.append((self.path, body))
                status, payload = site.answer(self.path)
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                if status != 204:
                    self.wfile.write(json.dumps(payload).encode())

            def log_message(self, *args: Any) -> None:
                pass

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.url = f"http://127.0.0.1:{self.server.server_address[1]}"
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def answer(self, path: str) -> tuple[int, dict[str, Any]]:
        if path == "/api/lite/claim":
            return (200, self.jobs.pop(0)) if self.jobs else (204, {})
        if path.endswith("/heartbeat"):
            return self.heartbeat_status, {"ok": self.heartbeat_status == 200}
        if path.endswith("/complete"):
            return self.complete_status, {"ok": self.complete_status == 200}
        return 200, {"ok": True}

    def paths(self) -> list[str]:
        return [path for path, _ in self.calls]

    def close(self) -> None:
        self.server.shutdown()
        self.server.server_close()


class WorkerTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name) / "media"
        (self.root / "Video" / "Movie").mkdir(parents=True)
        self.ffmpeg = Path(self.tmp.name) / "fake_ffmpeg.py"
        self.ffmpeg.write_text(FAKE_FFMPEG, encoding="utf-8")
        # The worker starts `<ffmpeg> <args>`; put this interpreter in front so
        # the same command works on Linux and on Windows.
        real_build = lite_worker.build_command

        def build_with_python(ffmpeg: str, argv: Any, source: Path, output: Path) -> list[str]:
            return [sys.executable, *real_build(ffmpeg, argv, source, output)]

        patcher = unittest.mock.patch.object(lite_worker, "build_command", build_with_python)
        patcher.start()
        self.addCleanup(patcher.stop)
        self.site = FakeSite()
        self.addCleanup(self.site.close)
        self.addCleanup(self.tmp.cleanup)

    def worker(self, **overrides: Any) -> Worker:
        settings = Settings(
            server_url=self.site.url,
            token="worker-token",
            media_root=str(self.root),
            ffmpeg=str(self.ffmpeg),
            poll_seconds=1,
            worker_name="testpc",
            heartbeat_seconds=0.2,
            **overrides,
        )
        return Worker(settings)

    def job(self, mode: str = "ok", job_id: str = "aaaaaaaa11111111") -> dict[str, Any]:
        (self.root / "Video" / "Movie" / "Film.mkv").write_text(mode)
        return {
            "job_id": job_id,
            "source": "Video/Movie/Film.mkv",
            "output": f"Video/.lite-tmp/{job_id}.mp4",
            "argv": ["-y", "-i", "{in}", "-progress", "pipe:1", "{out}"],
            "duration_seconds": 10.0,
            "lease_seconds": 300,
        }

    def output(self, job_id: str = "aaaaaaaa11111111") -> Path:
        return self.root / "Video" / ".lite-tmp" / f"{job_id}.mp4"

    def test_job_is_encoded_and_completed(self) -> None:
        self.site.jobs.append(self.job())
        self.assertEqual(0, self.worker().run(once=True))
        paths = [path for path in self.site.paths() if not path.endswith("/heartbeat")]
        self.assertEqual(["/api/lite/claim", "/api/lite/jobs/aaaaaaaa11111111/complete"], paths)
        self.assertEqual("encoded", self.output().read_text())
        self.assertEqual({"worker": "testpc", "encoders": ["libx264"]}, self.site.calls[0][1])
        self.assertEqual({"Bearer worker-token"}, set(self.site.tokens))

    def test_no_job_means_no_work(self) -> None:
        self.assertEqual(0, self.worker().run(once=True))
        self.assertEqual(["/api/lite/claim"], self.site.paths())

    def test_heartbeat_reports_progress(self) -> None:
        self.site.jobs.append(self.job("slow"))
        self.worker().run(once=True)
        beats = [body for path, body in self.site.calls if path.endswith("/heartbeat")]
        self.assertGreaterEqual(len(beats), 2)
        self.assertGreater(beats[-1]["percent"], 10)
        self.assertEqual(25.0, beats[-1]["fps"])
        self.assertEqual("/api/lite/jobs/aaaaaaaa11111111/complete", self.site.paths()[-1])

    def test_job_taken_away_stops_ffmpeg_and_removes_output(self) -> None:
        self.site.jobs.append(self.job("slow"))
        self.site.heartbeat_status = 409
        self.worker().run(once=True)
        self.assertFalse(self.output().exists())
        self.assertFalse(any(path.endswith(("/complete", "/fail")) for path in self.site.paths()))

    def test_ffmpeg_failure_is_reported_with_its_message(self) -> None:
        self.site.jobs.append(self.job("fail"))
        self.worker().run(once=True)
        path, body = self.site.calls[-1]
        self.assertEqual("/api/lite/jobs/aaaaaaaa11111111/fail", path)
        self.assertIn("rc=1", body["error"])
        self.assertIn("boom: invalid data", body["error"])
        self.assertFalse(self.output().exists())

    def test_refused_file_is_removed(self) -> None:
        self.site.jobs.append(self.job())
        self.site.complete_status = 422
        self.worker().run(once=True)
        self.assertFalse(self.output().exists())

    def test_missing_source_is_reported(self) -> None:
        job = self.job()
        (self.root / "Video" / "Movie" / "Film.mkv").unlink()
        self.site.jobs.append(job)
        self.worker().run(once=True)
        self.assertEqual("/api/lite/jobs/aaaaaaaa11111111/fail", self.site.paths()[-1])

    def test_unreachable_share_does_not_claim(self) -> None:
        self.site.jobs.append(self.job())
        settings = Settings(
            server_url=self.site.url,
            token="t",
            media_root=str(self.root / "not-mounted"),
            ffmpeg=str(self.ffmpeg),
            worker_name="testpc",
        )
        Worker(settings).run(once=True)
        self.assertEqual([], self.site.paths())
        self.assertEqual(1, len(self.site.jobs))

    def test_site_down_is_survived(self) -> None:
        settings = Settings(
            server_url="http://127.0.0.1:9",
            token="t",
            media_root=str(self.root),
            ffmpeg=str(self.ffmpeg),
            worker_name="testpc",
        )
        self.assertEqual(0, Worker(settings).run(once=True))

    def test_job_with_unsafe_paths_is_refused(self) -> None:
        job = self.job()
        job["output"] = "../outside.mp4"
        self.site.jobs.append(job)
        self.worker().run(once=True)
        path, body = self.site.calls[-1]
        self.assertTrue(path.endswith("/fail"))
        self.assertIn("refused", body["error"])
        self.assertFalse((self.root.parent / "outside.mp4").exists())

    def test_stop_abandons_the_job_without_reporting(self) -> None:
        self.site.jobs.append(self.job("slow"))
        worker = self.worker()
        threading.Timer(0.3, worker.stop).start()
        worker.run()
        self.assertFalse(self.output().exists())
        self.assertFalse(any(path.endswith(("/complete", "/fail")) for path in self.site.paths()))


class HelpersTest(unittest.TestCase):
    def test_resolve_under_joins_forward_slashes(self) -> None:
        self.assertEqual(Path("/mnt/media/Video/Movie/x.mkv"), resolve_under("/mnt/media", "Video/Movie/x.mkv"))

    def test_resolve_under_refuses_escapes(self) -> None:
        for bad in ("", "/etc/passwd", "../x", "Video/../../x", "C:/x", "Video//x", "Video\\..\\x", "\\\\host\\share"):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                resolve_under("/mnt/media", bad)

    def test_build_command_fills_placeholders(self) -> None:
        command = build_command(
            "ffmpeg", ["-i", "{in}", "-c:v", "libx264", "{out}"], Path("/m/a.mkv"), Path("/m/b.mp4")
        )
        self.assertEqual(["ffmpeg", "-i", str(Path("/m/a.mkv")), "-c:v", "libx264", str(Path("/m/b.mp4"))], command)

    def test_build_command_refuses_odd_argv(self) -> None:
        for bad in (None, "ffmpeg -i x", ["-i", "{in}"], ["{in}", "{in}", "{out}"], ["{in}", "{out}", 5]):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                build_command("ffmpeg", bad, Path("/a"), Path("/b"))

    def test_settings_require_the_three_basics(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "w.toml"
            path.write_text('server_url = "http://x/"\ntoken = "t"\n')
            with self.assertRaises(ValueError):
                Settings.load(path)
            path.write_text('server_url = "http://x/"\ntoken = "t"\nmedia_root = \'\\\\192.168.1.2\\media\'\n')
            settings = Settings.load(path)
            self.assertEqual("http://x", settings.server_url)
            self.assertEqual("\\\\192.168.1.2\\media", settings.media_root)
            self.assertTrue(settings.worker_name)

    def test_example_settings_parse(self) -> None:
        example = Path(__file__).with_name("lite-worker.example.toml")
        with self.assertRaises(ValueError):  # the token is left empty on purpose
            Settings.load(example)

    def test_api_is_importable_without_side_effects(self) -> None:
        self.assertTrue(callable(Api) and hasattr(lite_worker, "main"))


if __name__ == "__main__":
    unittest.main()
