"""The /simulate spend cap.

Two properties matter: the ceiling actually stops calls before they cost money,
and the limiter's own storage cannot grow without bound.
"""

import pytest
from fastapi.testclient import TestClient

from app.model.schemas import AIResponse
from app.services.rate_limit import MAX_TRACKED_CALLERS, FixedWindowLimiter


# --- The limiter in isolation -----------------------------------------------


def test_allows_up_to_the_limit_then_refuses():
    limiter = FixedWindowLimiter(limit=3, window_seconds=60)

    assert [limiter.check("a", now=0)[0] for _ in range(3)] == [True, True, True]

    allowed, retry_after = limiter.check("a", now=0)

    assert allowed is False
    assert retry_after > 0


def test_window_resets_after_it_elapses():
    limiter = FixedWindowLimiter(limit=1, window_seconds=60)

    assert limiter.check("a", now=0)[0] is True
    assert limiter.check("a", now=30)[0] is False
    assert limiter.check("a", now=61)[0] is True


def test_callers_are_counted_independently():
    limiter = FixedWindowLimiter(limit=1, window_seconds=60)

    assert limiter.check("a", now=0)[0] is True
    assert limiter.check("b", now=0)[0] is True
    assert limiter.check("a", now=0)[0] is False


def test_retry_after_never_exceeds_the_window():
    limiter = FixedWindowLimiter(limit=1, window_seconds=60)
    limiter.check("a", now=0)

    _, retry_after = limiter.check("a", now=0)

    assert 1 <= retry_after <= 61


def test_storage_is_bounded_under_caller_churn():
    """The key is caller-controlled, so unbounded growth would be a leak.

    services/memory.py is an unbounded module-level dict; this must not copy it.
    """
    limiter = FixedWindowLimiter(limit=1, window_seconds=60)

    for i in range(MAX_TRACKED_CALLERS * 2):
        limiter.check(f"caller-{i}", now=0)

    assert limiter.tracked <= MAX_TRACKED_CALLERS


def test_eviction_drops_the_least_recently_seen():
    limiter = FixedWindowLimiter(limit=10, window_seconds=60)

    limiter.check("oldest", now=0)
    for i in range(MAX_TRACKED_CALLERS):
        limiter.check(f"filler-{i}", now=0)

    assert limiter.tracked <= MAX_TRACKED_CALLERS
    assert "oldest" not in limiter._hits


# --- Through the endpoint ---------------------------------------------------


@pytest.fixture
def client(monkeypatch):
    from app.routes import simulation

    calls = []

    def fake_generate_json(prompt):
        calls.append(prompt)
        return AIResponse(
            **{
                "reply": {
                    "from": "x <x@example.com>",
                    "subject": "s",
                    "body": "b",
                    "attachments": [],
                },
                "competencies": {
                    "legal_analysis": 50,
                    "communication": 50,
                    "client_management": 50,
                    "professionalism": 50,
                },
                "score": 50,
                "status": "average",
                "feedback": ["ok"],
                "next_action": "next",
            }
        )

    monkeypatch.setattr(simulation.gemini, "generate_json", fake_generate_json)
    monkeypatch.setattr(simulation.simulate_limiter, "limit", 3)
    simulation.simulate_limiter.reset()

    from app.main import app

    test_client = TestClient(app)
    test_client.model_calls = calls

    yield test_client

    simulation.simulate_limiter.reset()


def _post(client):
    return client.post("/simulate", json={"mission_id": 1, "body": "نص الرد."})


def test_endpoint_returns_429_past_the_ceiling(client):
    for _ in range(3):
        assert _post(client).status_code == 200

    response = _post(client)

    assert response.status_code == 429
    assert "Retry-After" in response.headers


def test_a_throttled_request_never_reaches_the_model(client):
    for _ in range(3):
        _post(client)

    before = len(client.model_calls)
    assert _post(client).status_code == 429

    assert len(client.model_calls) == before, "throttled requests must cost nothing"


def test_throttling_does_not_apply_to_reads(client):
    for _ in range(3):
        _post(client)

    assert _post(client).status_code == 429
    assert client.get("/missions").status_code == 200
