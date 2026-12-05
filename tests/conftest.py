"""Make the repo importable as the `app` package (mirrors demo.sh's `ln -s $ROOT app`)."""

import pathlib
import sys
import types

ROOT = pathlib.Path(__file__).resolve().parent.parent

if "app" not in sys.modules:
    pkg = types.ModuleType("app")
    pkg.__path__ = [str(ROOT)]
    sys.modules["app"] = pkg

import json  # noqa: E402  (must follow the `app` package shim above)

import pytest  # noqa: E402

FIXTURES = pathlib.Path(__file__).resolve().parent / "fixtures"


@pytest.fixture
def simulations_dir(tmp_path, monkeypatch):
    """يحوّل مخزن المحاكاة إلى مجلد مؤقت.

    بدونه يكتب أي اختبار تأليف في data/simulations الحقيقي — أي في محتوى إنتاج
    لا يتعقّبه git، فلا يُلاحظ التلوث في أي diff.
    """
    from app.services import simulation_store as store

    target = tmp_path / "simulations"
    target.mkdir()
    monkeypatch.setattr(store, "SIMULATIONS_DIR", target)

    return target


@pytest.fixture
def three_mission_sim(simulations_dir):
    """محاكاة من ثلاث مهام — الدليل على أن الطول لم يعد مثبتاً على 8."""
    data = json.loads((FIXTURES / "sim_three_missions.json").read_text("utf-8"))
    (simulations_dir / f"{data['id']}.json").write_text(
        json.dumps(data, ensure_ascii=False), encoding="utf-8"
    )

    return data
