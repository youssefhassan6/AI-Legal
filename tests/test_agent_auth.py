"""The full enforcement matrix from contracts/agent-api.md.

``agent_auth`` decides whether enforcement is active once, at import, so each
test reloads the module tree with the environment it wants. That mirrors how the
service actually behaves — the key is read at startup, not per request.
"""

import importlib

import pytest
from fastapi.testclient import TestClient

PROTECTED_GETS = [
    "/missions",
    "/missions/1",
    "/documents",
    "/sessions/web-test/history",
    "/admin/simulations",
    # المسارات المُوجَّهة بمحاكاة. تُعدَّد هنا صراحةً لأن الحماية تُعلَّق على كل
    # router على حدة لا كوسيط عام — router جديد بلا Depends يمر بلا حراسة، ولا
    # شيء يكشفه إلا هذه القائمة.
    "/simulations",
    "/simulations/builtin",
    "/simulations/builtin/missions",
    "/simulations/builtin/missions/1",
    "/simulations/builtin/documents",
    "/simulations/builtin/characters",
]

OPEN_PATHS = ["/health"]


def build_client(monkeypatch, key: str | None):
    """Reload the app with AGENT_API_KEY set (or not) and return a client."""
    if key is None:
        monkeypatch.delenv("AGENT_API_KEY", raising=False)
    else:
        monkeypatch.setenv("AGENT_API_KEY", key)

    import app.config

    importlib.reload(app.config)

    import app.services.agent_auth
    import app.services.rate_limit

    importlib.reload(app.services.rate_limit)
    importlib.reload(app.services.agent_auth)

    import app.routes.admin_simulations
    import app.routes.simulation

    importlib.reload(app.routes.simulation)
    importlib.reload(app.routes.admin_simulations)

    import app.main

    importlib.reload(app.main)

    return TestClient(app.main.app)


@pytest.fixture(autouse=True)
def _restore_modules():
    """Leave the module tree as the other test files expect to find it."""
    yield

    import app.config

    importlib.reload(app.config)

    import app.services.agent_auth
    import app.services.rate_limit

    importlib.reload(app.services.rate_limit)
    importlib.reload(app.services.agent_auth)

    import app.routes.admin_simulations
    import app.routes.simulation

    importlib.reload(app.routes.simulation)
    importlib.reload(app.routes.admin_simulations)

    import app.main

    importlib.reload(app.main)


# --- Key configured: enforcement active -------------------------------------


@pytest.mark.parametrize("path", PROTECTED_GETS)
def test_missing_key_is_rejected(monkeypatch, path):
    client = build_client(monkeypatch, "s3cret-value")

    response = client.get(path)

    assert response.status_code == 401
    assert response.json()["detail"] == "Missing agent key."


@pytest.mark.parametrize("path", PROTECTED_GETS)
def test_wrong_key_is_rejected(monkeypatch, path):
    client = build_client(monkeypatch, "s3cret-value")

    response = client.get(path, headers={"X-Agent-Key": "not-the-secret"})

    assert response.status_code == 401
    assert response.json()["detail"] == "Invalid agent key."


@pytest.mark.parametrize("path", PROTECTED_GETS)
def test_correct_key_is_accepted(monkeypatch, path):
    client = build_client(monkeypatch, "s3cret-value")

    response = client.get(path, headers={"X-Agent-Key": "s3cret-value"})

    assert response.status_code == 200


@pytest.mark.parametrize("path", OPEN_PATHS)
def test_health_stays_open_when_enforcing(monkeypatch, path):
    """The dashboard's status display probes this without a key."""
    client = build_client(monkeypatch, "s3cret-value")

    assert client.get(path).status_code == 200


def test_static_mount_stays_open_when_enforcing(monkeypatch):
    client = build_client(monkeypatch, "s3cret-value")

    assert client.get("/static/index.html").status_code == 200


def test_simulate_is_rejected_without_a_key_and_costs_nothing(monkeypatch):
    client = build_client(monkeypatch, "s3cret-value")

    import app.routes.simulation as sim

    called = []
    sim.gemini.generate_json = lambda prompt: called.append(prompt)

    response = client.post("/simulate", json={"mission_id": 1, "body": "hello"})

    assert response.status_code == 401
    assert called == [], "no model call may happen for an unauthenticated request"


def test_the_configured_secret_never_appears_in_a_response(monkeypatch):
    client = build_client(monkeypatch, "unmistakable-secret-value")

    for path in PROTECTED_GETS:
        for headers in ({}, {"X-Agent-Key": "wrong"}):
            body = client.get(path, headers=headers).text
            assert "unmistakable-secret-value" not in body


def test_admin_mutations_are_protected(monkeypatch):
    client = build_client(monkeypatch, "s3cret-value")

    assert client.post(
        "/admin/simulations", json={"name": "قضية"}
    ).status_code == 401
    assert client.delete("/admin/simulations/sim-1").status_code == 401
    assert client.put(
        "/admin/simulations/sim-1/missions/1", json={"title": "x"}
    ).status_code == 401


# --- No key configured: migration window ------------------------------------


@pytest.mark.parametrize("path", PROTECTED_GETS + OPEN_PATHS)
def test_everything_serves_when_no_key_is_configured(monkeypatch, path):
    """The deployment window: enforcement inactive rather than failing closed."""
    client = build_client(monkeypatch, None)

    assert client.get(path).status_code == 200


def test_a_stray_header_is_ignored_when_no_key_is_configured(monkeypatch):
    client = build_client(monkeypatch, None)

    assert client.get(
        "/missions", headers={"X-Agent-Key": "anything-at-all"}
    ).status_code == 200


def test_startup_warns_loudly_when_unprotected(monkeypatch, caplog):
    monkeypatch.delenv("AGENT_API_KEY", raising=False)

    import app.config

    importlib.reload(app.config)

    import app.services.agent_auth as auth

    importlib.reload(auth)

    with caplog.at_level("WARNING"):
        auth.warn_if_unprotected()

    assert any(
        "INACTIVE" in r.message and "AGENT_API_KEY" in r.message
        for r in caplog.records
    )


def test_startup_is_quiet_about_secrets_when_protected(monkeypatch, caplog):
    monkeypatch.setenv("AGENT_API_KEY", "unmistakable-secret-value")

    import app.config

    importlib.reload(app.config)

    import app.services.agent_auth as auth

    importlib.reload(auth)

    with caplog.at_level("INFO"):
        auth.warn_if_unprotected()

    assert any("ACTIVE" in r.message for r in caplog.records)
    assert not any("unmistakable-secret-value" in r.message for r in caplog.records)
