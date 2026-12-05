"""الانتقال من طبقة تعديلات الرسائل إلى المحاكاة المؤلَّفة.

الخاصية الوحيدة التي تهم: **متدرب في منتصف تدريبه لا يتغير عليه شيء**. القضية
المدمجة صارت للقراءة فقط، فلو اختفت تعديلات المشرف معها لعاد كل متدرب جارٍ يتلقى
نصاً لم يكن يتلقاه — وهو تغيير صامت في محتوى تقييمٍ قائم.
"""

import json

import pytest

from app.services import overrides_migration as migration
from app.services import simulation_store as store


@pytest.fixture
def legacy(tmp_path, monkeypatch, simulations_dir):
    path = tmp_path / "mission_email_overrides.json"
    monkeypatch.setattr(migration, "LEGACY_PATH", path)

    return path


def write_legacy(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")


def test_no_legacy_file_means_no_migration(legacy):
    assert migration.run() is None
    assert not store.exists(migration.MIGRATED_ID)


def test_an_empty_legacy_file_migrates_nothing(legacy):
    write_legacy(legacy, {})

    assert migration.run() is None
    assert not store.exists(migration.MIGRATED_ID)


def test_overrides_become_a_published_simulation(legacy):
    write_legacy(legacy, {
        "1": {"subject": "موضوع معدَّل", "body": "نص معدَّل"},
        "3": {"from": "عبدالله <Abdullah@zamakhchary.com>"},
    })

    sim_id = migration.run()

    assert sim_id == migration.MIGRATED_ID

    migrated = store.load(sim_id)

    assert migrated.state == "published"
    assert migrated.builtin is False
    assert len(migrated.missions) == 8

    first = store.mission_of(migrated, 1)
    assert first["email"]["subject"] == "موضوع معدَّل"
    assert first["email"]["body"] == "نص معدَّل"

    # الحقول غير المعدَّلة تبقى من الأصل، حقلاً بحقل كما كانت الطبقة القديمة تدمج.
    builtin = store.load("builtin")
    assert (
        store.mission_of(migrated, 2)["email"]["subject"]
        == store.mission_of(builtin, 2)["email"]["subject"]
    )
    # والمهمة 3 أخذت المرسِل وحده، وأبقت موضوعها الأصلي.
    assert store.mission_of(migrated, 3)["email"]["from"] == "عبدالله <Abdullah@zamakhchary.com>"
    assert (
        store.mission_of(migrated, 3)["email"]["body"]
        == store.mission_of(builtin, 3)["email"]["body"]
    )


def test_the_builtin_case_returns_to_its_shipped_wording(legacy):
    original = store.mission_of(store.load("builtin"), 1)["email"]["subject"]

    write_legacy(legacy, {"1": {"subject": "موضوع معدَّل"}})
    migration.run()

    assert store.mission_of(store.load("builtin"), 1)["email"]["subject"] == original


def test_the_legacy_file_is_retired_and_a_second_run_is_a_no_op(legacy):
    write_legacy(legacy, {"1": {"subject": "موضوع معدَّل"}})

    migration.run()

    assert not legacy.exists()
    assert legacy.with_suffix(".json.migrated").exists()

    revision = store.load(migration.MIGRATED_ID).revision

    assert migration.run() is None
    assert store.load(migration.MIGRATED_ID).revision == revision


def test_a_corrupt_legacy_file_is_left_alone_rather_than_crashing_startup(legacy):
    legacy.write_text("{ not json", encoding="utf-8")

    assert migration.run() is None
    assert legacy.exists(), "a file we could not read must stay for a human to inspect"
