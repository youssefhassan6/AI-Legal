"""Spend cap for POST /simulate — the only endpoint that costs money per call.

A fixed window per caller, held in process. Deliberately not a library: the
service is a single uvicorn worker behind a loopback interface with one known
client, and pulling in a rate-limiting dependency tree for one counter would be
more code to keep patched than the counter is.

The purpose is to stop a runaway loop or a compromised caller from burning the
Gemini quota, not to withstand a distributed attacker.

Note the size ceiling. ``services/memory.py`` is an unbounded module-level dict,
and repeating that pattern in a structure keyed by caller-controlled input would
turn this into a memory leak.
"""

import threading
import time
from collections import OrderedDict

from app.config import settings

# Hard ceiling on tracked callers. Well above the single expected client, and
# small enough that the dict can never be a memory problem.
MAX_TRACKED_CALLERS = 4096


class FixedWindowLimiter:

    def __init__(self, limit: int, window_seconds: int):
        self.limit = limit
        self.window = window_seconds
        self._hits: "OrderedDict[str, tuple[float, int]]" = OrderedDict()
        self._lock = threading.Lock()

    def check(self, key: str, now: float | None = None) -> tuple[bool, int]:
        """Record a hit. Returns (allowed, retry_after_seconds)."""
        now = time.monotonic() if now is None else now

        with self._lock:
            window_start, count = self._hits.get(key, (now, 0))

            if now - window_start >= self.window:
                window_start, count = now, 0

            count += 1
            self._hits[key] = (window_start, count)
            self._hits.move_to_end(key)

            # Evict least-recently-seen callers rather than growing without end.
            while len(self._hits) > MAX_TRACKED_CALLERS:
                self._hits.popitem(last=False)

            if count > self.limit:
                retry_after = max(1, int(self.window - (now - window_start)) + 1)
                return False, retry_after

        return True, 0

    def reset(self) -> None:
        """Test helper — clears all tracked callers."""
        with self._lock:
            self._hits.clear()

    @property
    def tracked(self) -> int:
        return len(self._hits)


simulate_limiter = FixedWindowLimiter(
    limit=settings.SIMULATE_RATE_LIMIT,
    window_seconds=settings.SIMULATE_RATE_WINDOW,
)
