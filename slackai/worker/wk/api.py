"""iWorks slackai/api.php 호출. 워커는 밖으로 나가는 요청만 한다."""

from __future__ import annotations

import json
import urllib.error
import urllib.request


class ApiError(Exception):
    def __init__(self, message: str, status: int = 0):
        super().__init__(message)
        self.status = status


class Api:
    def __init__(self, url: str, token: str, timeout: int = 120, opener=None):
        self.url = url
        self.token = token
        self.timeout = timeout
        self._open = opener or urllib.request.urlopen

    def post(self, route: str, body: dict) -> dict:
        data = json.dumps(body, ensure_ascii=False).encode("utf-8")
        req = urllib.request.Request(
            f"{self.url}?r={route}", data=data, method="POST",
            headers={"Content-Type": "application/json", "Authorization": f"Bearer {self.token}"},
        )
        try:
            with self._open(req, timeout=self.timeout) as response:
                raw = response.read()
        except urllib.error.HTTPError as e:
            detail = ""
            try:
                detail = str(json.loads(e.read()).get("detail") or "")
            except (ValueError, AttributeError, OSError):
                pass
            raise ApiError(detail or f"HTTP {e.code}", e.code) from e
        except (OSError, ValueError) as e:
            raise ApiError(f"iWorks 에 연결하지 못했습니다: {e!r}") from e
        try:
            out = json.loads(raw)
        except ValueError as e:
            raise ApiError("iWorks 응답이 JSON 이 아닙니다") from e
        if not isinstance(out, dict):
            raise ApiError("iWorks 응답 형식이 다릅니다")
        return out

    def poll(self, worker: str) -> dict:
        return self.post("worker/poll", {"worker": worker})

    def claim(self, worker: str, kinds: list[str] | None = None) -> dict | None:
        body = {"worker": worker, "kinds": kinds} if kinds else {"worker": worker}
        return self.post("worker/claim", body).get("job")

    def progress(self, job_id: int, worker: str, text: str) -> None:
        self.post("worker/report", {"job_id": job_id, "worker": worker, "event": "progress", "progress": text})

    def done(self, job_id: int, worker: str, result: dict, usage: dict) -> None:
        self.post("worker/report", {"job_id": job_id, "worker": worker, "event": "done", "result": result, "usage": usage})

    def failed(self, job_id: int, worker: str, error: str, retryable: bool, usage: dict | None = None) -> None:
        self.post("worker/report", {"job_id": job_id, "worker": worker, "event": "failed", "error": error,
                                    "retryable": retryable, "usage": usage or {}})

    def preview(self, request_id: str) -> dict:
        """--dry-run 용: 그 티켓의 접수 분석 입력."""
        return self.post("worker/preview", {"id": request_id, "kind": "triage"})["input"]
