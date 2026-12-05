"""Pin the input length limits that already exist in model/request.py.

The security audit reported missing length limits. Verification showed they are
already present and enforced by FastAPI before any model call. These tests exist
so the limits cannot be removed by accident — deliberately NOT a second layer of
validation, which would be duplication rather than defence.
"""

import pytest
from pydantic import ValidationError

from app.model.request import SimulationRequest

SUBJECT_MAX = 300
BODY_MAX = 8000


def test_subject_limit_is_300():
    SimulationRequest(mission_id=1, subject="x" * SUBJECT_MAX, body="ok")

    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=1, subject="x" * (SUBJECT_MAX + 1), body="ok")


def test_body_limit_is_8000():
    SimulationRequest(mission_id=1, body="x" * BODY_MAX)

    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=1, body="x" * (BODY_MAX + 1))


def test_body_is_required_and_non_empty():
    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=1, body="")

    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=1)


def test_session_id_bounds_are_enforced():
    SimulationRequest(mission_id=1, session_id="s", body="ok")

    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=1, session_id="x" * 101, body="ok")

    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=1, session_id="", body="ok")


def test_mission_id_must_be_positive():
    with pytest.raises(ValidationError):
        SimulationRequest(mission_id=0, body="ok")


def test_body_still_accepts_the_answer_alias():
    """Kept for compatibility with older callers; asserted so it is not lost."""
    assert SimulationRequest(mission_id=1, answer="ok").body == "ok"


def test_oversized_body_is_rejected_before_the_model_is_called():
    """An 8001-character body must never reach the paid model call."""
    from fastapi.testclient import TestClient

    from app.main import app
    from app.routes import simulation

    called = []

    def tripwire(prompt):
        called.append(prompt)
        raise AssertionError("model must not be called for invalid input")

    original = simulation.gemini.generate_json
    simulation.gemini.generate_json = tripwire
    try:
        response = TestClient(app).post(
            "/simulate", json={"mission_id": 1, "body": "x" * (BODY_MAX + 1)}
        )
    finally:
        simulation.gemini.generate_json = original

    assert response.status_code == 422
    assert called == []
