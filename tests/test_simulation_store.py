"""خصائص مخزن المحاكاة.

الخاصية المركزية: **المحتوى يُقرأ عند كل نداء، لا عند الاستيراد**. عليها يقوم
التأليف كله — مشرف يحفظ مهمة من اللوحة يجب أن يرى أثرها في البريد التالي دون
إعادة تشغيل خدمة. وإلى جانبها ثلاث خصائص حماية: القضية المدمجة لا تُكتب،
والكتابة على نسخة قديمة لا تمسّ الملف، ومستندات محاكاة لا تتسرب إلى أخرى.
"""

import json

import pytest

from app.model.simulation import SimulationDoc
from app.services import case_data
from app.services import simulation_store as store


def _read(simulations_dir, sim_id):
    return json.loads((simulations_dir / f"{sim_id}.json").read_text("utf-8"))


def test_an_edit_is_visible_to_the_next_call_without_restart(
    simulations_dir, three_mission_sim
):
    before = case_data.get_mission(1, "sim-lease")
    assert before["email"]["subject"] == "قضية إيجار جديدة"

    # كتابة مباشرة على القرص من خلف ظهر العملية، كما لو حفظها مشرف آخر.
    raw = _read(simulations_dir, "sim-lease")
    raw["missions"][0]["email"]["subject"] = "موضوع محدَّث"
    (simulations_dir / "sim-lease.json").write_text(
        json.dumps(raw, ensure_ascii=False), encoding="utf-8"
    )

    after = case_data.get_mission(1, "sim-lease")
    assert after["email"]["subject"] == "موضوع محدَّث"


def test_the_builtin_case_refuses_every_write(simulations_dir):
    builtin = store.load("builtin")
    builtin.name = "محاولة تعديل"

    with pytest.raises(store.ReadOnlyError):
        store.save(builtin)

    with pytest.raises(store.ReadOnlyError):
        store.delete("builtin")


def test_a_stale_revision_is_rejected_and_changes_nothing(
    simulations_dir, three_mission_sim
):
    original = (simulations_dir / "sim-lease.json").read_bytes()

    doc = store.load("sim-lease")
    doc.name = "اسم من محرر قديم"

    with pytest.raises(store.StaleRevisionError) as exc:
        store.save(doc, expected_revision=doc.revision - 1)

    assert exc.value.current_revision == doc.revision
    assert (simulations_dir / "sim-lease.json").read_bytes() == original


def test_a_matching_revision_saves_and_bumps(simulations_dir, three_mission_sim):
    doc = store.load("sim-lease")
    opened_at = doc.revision
    saved = store.save(doc, expected_revision=opened_at, updated_by="admin@example.com")

    assert saved.revision == opened_at + 1
    assert saved.updated_by == "admin@example.com"
    assert store.load("sim-lease").revision == saved.revision


@pytest.mark.parametrize("bad", ["../escape", "a/b", "", "UPPER", "x" * 61])
def test_slug_validation_rejects_path_traversal(simulations_dir, bad):
    with pytest.raises(store.SimulationError):
        store.validate_slug(bad)


def test_documents_never_leak_across_simulations(simulations_dir, three_mission_sim):
    lease_docs = {
        doc["id"] for doc in case_data.documents_available_until(3, "sim-lease")
    }
    builtin_docs = {
        doc["id"] for doc in case_data.documents_available_until(8, "builtin")
    }

    assert lease_docs == {"lease_contract", "notice"}
    assert not lease_docs & builtin_docs


def test_disclosure_is_still_progressive_within_a_simulation(
    simulations_dir, three_mission_sim
):
    assert [d["id"] for d in case_data.documents_available_until(1, "sim-lease")] == [
        "lease_contract"
    ]
    assert [d["id"] for d in case_data.documents_available_until(2, "sim-lease")] == [
        "lease_contract",
        "notice",
    ]


def test_the_sender_line_is_derived_from_the_simulations_own_cast(
    simulations_dir, three_mission_sim
):
    mission = case_data.get_mission(2, "sim-lease")

    # لا حقل مرسِل في نموذج التأليف: السطر مُشتقّ، فلا يمكن كتابة عنوان حر.
    assert mission["email"]["from"] == "منى <abdullah@zamakhchary.com>"


def test_the_builtin_keeps_its_original_sender_line_verbatim(simulations_dir):
    mission = case_data.get_mission(1, "builtin")

    assert mission["email"]["from"] == "خالد <khalid@zamakhchary.com>"


def test_two_characters_may_not_share_one_mailbox(simulations_dir):
    with pytest.raises(ValueError, match="صندوق بريد مستخدم بالفعل"):
        SimulationDoc(
            id="sim-x",
            name="س",
            characters=[
                {"key": "a", "name": "أ", "mailbox": "one@example.com"},
                {"key": "b", "name": "ب", "mailbox": "ONE@example.com"},
            ],
        )


def test_simulation_length_comes_from_its_own_missions(
    simulations_dir, three_mission_sim
):
    assert case_data.final_mission_id("sim-lease") == 3
    assert case_data.final_mission_id("builtin") == 8
