"""تأليف المحاكاة من طرف الـ Agent.

الخصائص المؤكَّدة هنا هي ما يفصل محرراً يُعتمد عليه عن محرر يُتجنَّب: المسودة
تحفظ النقص ولا تحفظ الخطأ، والنشر يكشف كل الثغرات دفعةً واحدة، والقضية المدمجة
لا تُكتب، والحدود مذكورة في رسالتها.
"""

import pytest
from fastapi.testclient import TestClient

from app.main import app

client = TestClient(app)

WEIGHTS = {
    "legal_analysis": 0.25,
    "communication": 0.25,
    "client_management": 0.25,
    "professionalism": 0.25,
}

BRANCHING = {
    status: {"reply_guidance": f"أسلوب {status}", "next_action": f"التالي بعد {status}"}
    for status in ("excellent", "average", "poor")
}


def complete_mission(**overrides) -> dict:
    payload = {
        "day": 1,
        "character": "partner",
        "title": "مهمة",
        "subject": "موضوع",
        "body": "نص",
        "attachments": [],
        "goal": "هدف",
        "evaluation": ["معيار"],
        "weights": WEIGHTS,
        "branching": BRANCHING,
    }
    payload.update(overrides)

    return payload


def write_full_case(sim_id: str, **fields):
    """أقل قضية كاملة تجيز النشر. النشر بلا حقيقةِ قضيةٍ يعني مقيّماً بلا مرجع."""
    payload = {"summary": "ملخص القضية الكاملة للاختبار."}
    payload.update(fields)

    return client.put(f"/admin/simulations/{sim_id}/full-case", json=payload)


@pytest.fixture
def draft(simulations_dir):
    created = client.post("/admin/simulations", json={"name": "قضية إيجار"})
    assert created.status_code == 201, created.text

    sim = created.json()
    client.post(
        f"/admin/simulations/{sim['id']}/characters",
        json={
            "key": "partner", "name": "سعد", "role": "الشريك",
            "mailbox": "khalid@zamakhchary.com", "revision": sim["revision"],
        },
    )

    return client.get(f"/admin/simulations/{sim['id']}").json()


def test_a_new_simulation_starts_as_an_unpublishable_draft(simulations_dir):
    sim = client.post("/admin/simulations", json={"name": "قضية جديدة"}).json()

    assert sim["state"] == "draft"
    assert sim["validation"]["publishable"] is False
    assert any(gap["field"] == "missions" for gap in sim["validation"]["gaps"])


def test_authoring_end_to_end_produces_a_publishable_simulation(draft):
    sim_id = draft["id"]

    doc = client.post(
        f"/admin/simulations/{sim_id}/documents",
        json={"id": "lease", "title": "عقد الإيجار", "content": "بنود", "revision": draft["revision"]},
    )
    assert doc.status_code == 201, doc.text

    case = write_full_case(sim_id)
    assert case.status_code == 200, case.text

    mission = client.post(
        f"/admin/simulations/{sim_id}/missions",
        json={**complete_mission(attachments=["lease"]), "revision": case.json()["revision"]},
    )
    assert mission.status_code == 201, mission.text
    assert mission.json()["validation"]["publishable"] is True

    published = client.post(
        f"/admin/simulations/{sim_id}/publish",
        json={"revision": mission.json()["revision"]},
    )
    assert published.status_code == 200, published.text
    assert published.json()["state"] == "published"


def test_a_draft_accepts_an_incomplete_mission(draft):
    """المهمة خمسة عشر حقلاً؛ حفظٌ يُرفض جملةً يُفقد المشرف كل ما كتب."""
    response = client.post(
        f"/admin/simulations/{draft['id']}/missions",
        json={"subject": "موضوع فقط", "revision": draft["revision"]},
    )

    assert response.status_code == 201, response.text

    gaps = {gap["field"] for gap in response.json()["validation"]["gaps"]}
    assert "goal" in gaps
    assert "weights" in gaps
    assert response.json()["validation"]["publishable"] is False


def test_a_published_simulation_refuses_an_edit_that_leaves_a_gap(draft):
    sim_id = draft["id"]
    client.post(
        f"/admin/simulations/{sim_id}/documents",
        json={"id": "lease", "title": "عقد", "content": "ن"},
    )
    client.post(f"/admin/simulations/{sim_id}/missions", json=complete_mission())
    write_full_case(sim_id)
    published = client.post(f"/admin/simulations/{sim_id}/publish", json={})
    assert published.status_code == 200, published.text

    response = client.put(
        f"/admin/simulations/{sim_id}/missions/1",
        json={"goal": "   "},
    )

    assert response.status_code == 422
    assert "منشورة" in response.json()["detail"]


def test_weights_that_do_not_total_one_are_refused_on_save(draft):
    response = client.post(
        f"/admin/simulations/{draft['id']}/missions",
        json=complete_mission(
            weights={
                "legal_analysis": 0.2, "communication": 0.35,
                "client_management": 0.1, "professionalism": 0.3,
            }
        ),
    )

    assert response.status_code == 422
    assert "100%" in response.json()["detail"]


def test_publish_reports_every_gap_not_the_first(draft):
    sim_id = draft["id"]

    client.post(
        f"/admin/simulations/{sim_id}/missions",
        json=complete_mission(
            day=2,                       # يوم غير متسلسل
            branching={},                # تفريع ناقص كلياً
            attachments=["ghost"],       # مرفق غير موجود
            character="nobody",          # شخصية غير معرَّفة
        ),
    )

    response = client.post(f"/admin/simulations/{sim_id}/publish", json={})

    assert response.status_code == 422
    gaps = response.json()["detail"]["gaps"]
    fields = {gap["field"] for gap in gaps}

    assert "day" in fields
    assert "character" in fields
    assert "email.attachments" in fields
    assert {"branching.excellent", "branching.average", "branching.poor"} <= fields


# --------------------------------------------------------------- القضية الكاملة


def test_publishing_without_a_full_case_is_refused(draft):
    """محاكاة منشورة بلا حقيقة قضية تعني مقيّماً يحكم على الشكل وحده."""
    sim_id = draft["id"]
    client.post(f"/admin/simulations/{sim_id}/missions", json=complete_mission())

    response = client.post(f"/admin/simulations/{sim_id}/publish", json={})

    assert response.status_code == 422
    fields = {gap["field"] for gap in response.json()["detail"]["gaps"]}
    assert "full_case.summary" in fields


def test_the_full_case_is_patched_not_replaced(draft):
    """شاشة واحدة تُحفَظ على دفعات؛ حفظُ الوقائع يجب ألا يمحو التحليل."""
    sim_id = draft["id"]

    first = write_full_case(sim_id, legal_analysis="تحليل كامل")
    assert first.status_code == 200, first.text

    second = client.put(
        f"/admin/simulations/{sim_id}/full-case",
        json={
            "facts": [{"id": "delay", "text": "تأخر التسليم 45 يوماً."}],
            "revision": first.json()["revision"],
        },
    )

    case = second.json()["full_case"]
    assert case["legal_analysis"] == "تحليل كامل"
    assert case["summary"] == "ملخص القضية الكاملة للاختبار."
    assert [fact["id"] for fact in case["facts"]] == ["delay"]


def test_a_mission_may_not_reveal_a_fact_that_does_not_exist(draft):
    sim_id = draft["id"]
    write_full_case(sim_id, facts=[{"id": "delay", "text": "تأخر التسليم."}])

    response = client.post(
        f"/admin/simulations/{sim_id}/missions",
        json=complete_mission(revealed_facts=["delay", "ghost"]),
    )

    assert response.status_code == 201, response.text
    gaps = {gap["field"] for gap in response.json()["validation"]["gaps"]}
    assert "revealed_facts" in gaps


def test_a_mission_may_not_reveal_a_hidden_fact(draft):
    """وإلا صار الوسم وعداً يخالفه المحتوى: واقعة "لا تُكشف" تكشفها مهمة."""
    sim_id = draft["id"]
    write_full_case(
        sim_id,
        facts=[{"id": "secret", "text": "ما يخفيه العميل.", "hidden": True}],
    )

    response = client.post(
        f"/admin/simulations/{sim_id}/missions",
        json=complete_mission(revealed_facts=["secret"]),
    )

    gaps = [
        gap for gap in response.json()["validation"]["gaps"]
        if gap["field"] == "revealed_facts"
    ]
    assert gaps and "خفيّة" in gaps[0]["message"]


def test_duplicate_fact_ids_are_refused_on_save(draft):
    response = client.put(
        f"/admin/simulations/{draft['id']}/full-case",
        json={"facts": [
            {"id": "delay", "text": "أولى"},
            {"id": "delay", "text": "ثانية"},
        ]},
    )

    assert response.status_code == 422
    assert "مكرر" in response.json()["detail"]


def test_the_builtin_case_ships_with_a_full_case(simulations_dir):
    """الترحيل جزء من المنتج لا خطوة تشغيل: القضية المدمجة تحمل حقيقتها."""
    case = client.get("/admin/simulations/builtin").json()["full_case"]

    assert case["summary"].strip()
    assert case["correct_position"].strip()
    assert len(case["facts"]) >= 10
    assert any(fact["hidden"] for fact in case["facts"])


@pytest.mark.parametrize(
    "method,path,payload",
    [
        ("put", "/admin/simulations/builtin", {"name": "اسم آخر"}),
        ("put", "/admin/simulations/builtin/full-case", {"summary": "س"}),
        ("delete", "/admin/simulations/builtin", None),
        ("post", "/admin/simulations/builtin/characters",
         {"key": "x", "name": "س", "mailbox": "a@b.c"}),
        ("post", "/admin/simulations/builtin/documents", {"id": "d", "title": "ع"}),
        ("post", "/admin/simulations/builtin/missions", {"title": "م"}),
        ("post", "/admin/simulations/builtin/unpublish", {}),
    ],
)
def test_every_write_to_the_builtin_case_is_refused(simulations_dir, method, path, payload):
    response = getattr(client, method)(
        path, **({"json": payload} if payload is not None else {})
    )

    assert response.status_code == 409
    assert "للقراءة فقط" in response.json()["detail"]


def test_the_builtin_case_can_still_be_duplicated(simulations_dir):
    """الطريق الوحيد لتعديل القضية المدمجة — ولهذا لا يجوز أن يُمنع."""
    response = client.post(
        "/admin/simulations/builtin/duplicate", json={"name": "نسخة من قضية التوريد"}
    )

    assert response.status_code == 201, response.text
    copy = response.json()

    assert copy["state"] == "draft"
    assert copy["builtin"] is False
    assert len(copy["missions"]) == 8
    assert len(copy["characters"]) == 3

    # التعديل على النسخة لا يمس الأصل.
    client.put(f"/admin/simulations/{copy['id']}", json={"name": "اسم معدّل"})
    assert client.get("/admin/simulations/builtin").json()["name"] != "اسم معدّل"


def test_two_simulations_may_not_share_a_name(simulations_dir):
    client.post("/admin/simulations", json={"name": "قضية"})
    response = client.post("/admin/simulations", json={"name": "قضية"})

    assert response.status_code == 409


def test_a_second_character_may_not_reuse_a_bound_mailbox(draft):
    response = client.post(
        f"/admin/simulations/{draft['id']}/characters",
        json={"key": "other", "name": "منى", "mailbox": "KHALID@zamakhchary.com"},
    )

    assert response.status_code == 422
    assert "صندوق بريد" in response.json()["detail"]


def test_a_character_a_mission_sends_from_cannot_be_deleted(draft):
    client.post(f"/admin/simulations/{draft['id']}/missions", json=complete_mission())

    response = client.delete(f"/admin/simulations/{draft['id']}/characters/partner")

    assert response.status_code == 409
    assert "ترسل منها" in response.json()["detail"]


def test_an_attached_document_cannot_be_deleted(draft):
    sim_id = draft["id"]
    client.post(f"/admin/simulations/{sim_id}/documents", json={"id": "lease", "title": "ع"})
    client.post(
        f"/admin/simulations/{sim_id}/missions", json=complete_mission(attachments=["lease"])
    )

    response = client.delete(f"/admin/simulations/{sim_id}/documents/lease")

    assert response.status_code == 409
    assert "مرفق بالمهام" in response.json()["detail"]


def test_a_stale_revision_is_refused_with_the_current_one(draft):
    sim_id = draft["id"]
    client.put(f"/admin/simulations/{sim_id}", json={"name": "اسم أول", "revision": draft["revision"]})

    # محرر ثانٍ ما زال يحمل رقم النسخة القديم.
    response = client.put(
        f"/admin/simulations/{sim_id}", json={"name": "اسم ثانٍ", "revision": draft["revision"]}
    )

    assert response.status_code == 409
    assert "من مكان آخر" in response.json()["detail"]
    assert client.get(f"/admin/simulations/{sim_id}").json()["name"] == "اسم أول"


def test_the_document_limit_names_itself(draft):
    sim_id = draft["id"]

    for index in range(15):
        client.post(
            f"/admin/simulations/{sim_id}/documents",
            json={"id": f"doc{index}", "title": f"مستند {index}"},
        )

    response = client.post(
        f"/admin/simulations/{sim_id}/documents", json={"id": "extra", "title": "زائد"}
    )

    assert response.status_code == 422
    assert "15" in response.json()["detail"]


def test_an_oversized_body_is_refused(draft):
    response = client.post(
        f"/admin/simulations/{draft['id']}/missions",
        json=complete_mission(body="x" * 12001),
    )

    assert response.status_code == 422


def test_reordering_renumbers_missions(draft):
    sim_id = draft["id"]

    for title in ("الأولى", "الثانية", "الثالثة"):
        client.post(
            f"/admin/simulations/{sim_id}/missions", json=complete_mission(title=title)
        )

    response = client.put(
        f"/admin/simulations/{sim_id}/missions/order", json={"order": [3, 1, 2]}
    )

    assert response.status_code == 200, response.text
    titles = [m["title"] for m in response.json()["missions"]]
    ids = [m["id"] for m in response.json()["missions"]]

    assert titles == ["الثالثة", "الأولى", "الثانية"]
    assert ids == [1, 2, 3]


def test_a_partial_order_is_refused(draft):
    client.post(f"/admin/simulations/{draft['id']}/missions", json=complete_mission())

    response = client.put(
        f"/admin/simulations/{draft['id']}/missions/order", json={"order": []}
    )

    assert response.status_code == 422
