"""القضية الكاملة تصل المقيّم ولا تصل المتدرب أبداً.

هذه الخاصية لا يمكن الاستدلال عليها من السلوك: تسريبها لا يُسقط شيئاً ولا يظهر
في أي اختبار وظيفي — يصل المتدرب بريداً أطول قليلاً فيه حلّ القضية، وتنتهي
قيمة التدريب بصمت. لذلك تُؤكَّد هنا على الحدّين معاً:

* مسارات التسليم (ما تقرأه Laravel لتبني البريد والمرفقات) لا تحمل حرفاً منها.
* برومبت التقييم يحملها كاملةً — بما فيها الوقائع الخفيّة وغير المكشوفة بعد.

الحارس الأول هو القائمة البيضاء في `simulation_store` (تُبنى حقلاً حقلاً)، وهذه
الاختبارات هي ما يمنع أن يعيدها أحدٌ يوماً إلى `model_dump()` "لتبسيط الكود".
"""

import json

from fastapi.testclient import TestClient

from app.main import app
from app.services import simulation_store as store
from app.services.case_data import facts_revealed_until, get_mission
from app.services.prompt_builder import PromptBuilder

client = TestClient(app)

# نصوص موجودة في القضية الكاملة المدمجة وحدها. أي منها في مسار تسليم = تسريب.
SECRET_MARKERS = (
    "الموقف القانوني الصحيح",
    "site_readiness",
    "تأخرت شركة الأفق في تجهيز موقع التركيب",
    "يستعد المورد للتمسك بالقوة القاهرة",
)

# مفاتيح لا يجوز أن تظهر في أي رد تسليم، مهما تغيّر الشكل.
SECRET_KEYS = (
    "full_case", "significance", "correct_position", "expected_resolution",
    "legal_analysis", "strategy", "defenses", "risks", "common_mistakes",
    "goal", "evaluation", "weights", "branching", "revealed_facts",
    "expected_behaviors", "critical_mistakes",
)


def keys_of(payload) -> set:
    """كل المفاتيح على كل المستويات — التسريب المتداخل تسريب."""
    if isinstance(payload, dict):
        return set(payload) | {
            key for value in payload.values() for key in keys_of(value)
        }

    if isinstance(payload, list):
        return {key for item in payload for key in keys_of(item)}

    return set()


# ------------------------------------------------------------ مسارات التسليم


def test_the_delivery_mission_endpoint_carries_no_secret_field():
    response = client.get("/simulations/builtin/missions/1")

    assert response.status_code == 200
    assert keys_of(response.json()) & set(SECRET_KEYS) == set()


def test_the_delivery_mission_endpoint_still_carries_what_the_email_needs():
    """التضييق يجب ألا يكسر الإرسال: هذه هي الحقول التي تقرأها Laravel."""
    mission = client.get("/simulations/builtin/missions/1").json()

    assert mission["email"]["subject"]
    assert mission["email"]["body"]
    assert mission["email"]["from"]
    assert [doc["id"] for doc in mission["attachments"]] == [
        "case_summary", "supply_contract"
    ]
    assert all(doc["content"] for doc in mission["attachments"])


def test_delivered_documents_carry_no_significance():
    """المستند يصير PDF في يد المتدرب؛ دلالته معرفةُ مقيّم."""
    for path in ("/simulations/builtin/documents", "/documents"):
        payload = client.get(path).json()

        assert payload, path
        assert keys_of(payload) & set(SECRET_KEYS) == set(), path


def test_no_delivery_payload_contains_a_secret_marker():
    paths = [
        "/simulations/builtin/missions",
        "/simulations/builtin/missions/8",
        "/simulations/builtin/documents",
        "/simulations/builtin/characters",
        "/missions",
        "/missions/1",
        "/documents",
    ]

    for path in paths:
        body = json.dumps(client.get(path).json(), ensure_ascii=False)

        for marker in SECRET_MARKERS:
            assert marker not in body, f"{marker} تسرّب من {path}"


def test_the_authoring_endpoint_does_carry_the_full_case():
    """الحدّ الآخر: المشرف يجب أن يرى ما يحرّره، وإلا صار التأليف مستحيلاً."""
    payload = client.get("/simulations/builtin").json()

    assert payload["full_case"]["summary"].strip()
    assert payload["full_case"]["correct_position"].strip()


# ------------------------------------------------------------ برومبت التقييم


def build(mission_id: int = 1):
    return PromptBuilder().build(
        mission=get_mission(mission_id),
        trainee_subject="رد",
        trainee_body="نص رد المتدرب",
        simulation_id="builtin",
    )


def test_the_prompt_knows_the_whole_case_from_the_first_mission():
    prompt = build(1)

    assert "الموقف القانوني الصحيح المتوقع" in prompt.system_instruction
    assert "الحل/النتيجة المتوقعة للقضية" in prompt.system_instruction
    # وقائع لم تُكشف في المهمة الأولى، ومع ذلك يعرفها المقيّم منذ الآن.
    assert "رسوم شحن وتخزين إضافية" in prompt.system_instruction


def test_hidden_facts_reach_the_assessor_and_never_the_revealed_list():
    prompt = build(8)
    revealed = {fact["id"] for fact in facts_revealed_until(8)}

    assert "تأخرت شركة الأفق في تجهيز موقع التركيب" in prompt.system_instruction
    assert "واقعة خفيّة" in prompt.system_instruction
    assert "site_readiness_delay" not in revealed
    assert "supplier_force_majeure" not in revealed


def test_the_case_never_reaches_the_trainee_channel():
    prompt = build(4)

    for marker in SECRET_MARKERS:
        assert marker not in prompt.contents


def test_the_prompt_separates_truth_from_what_the_trainee_has():
    prompt = build(4)

    assert "حقيقة القضية الكاملة — معرفتك السرّية" in prompt.system_instruction
    assert "ما هو متاح للمتدرب حتى هذه اللحظة" in prompt.system_instruction


def test_the_prompt_states_the_fairness_rule():
    """الأثر العملي: لا خصم على بندٍ في مستند لم يُسلَّم بعد."""
    prompt = build(1)

    assert "قاعدة الإنصاف في التقييم" in prompt.system_instruction
    assert "لا تخصم أبداً على معلومة في القسم الأول لم تُكشف للمتدرب" in prompt.system_instruction
    assert "قاعدة السرّية" in prompt.system_instruction


def test_revealed_facts_accumulate_with_the_missions():
    early = {fact["id"] for fact in facts_revealed_until(1)}
    late = {fact["id"] for fact in facts_revealed_until(7)}

    assert "shipping_fees" not in early
    assert "shipping_fees" in late
    assert early <= late


def test_only_revealed_facts_appear_in_the_available_section():
    prompt = build(1)
    section = prompt.system_instruction.split("القسم الثالث")[0]
    available = section.split("ما هو متاح للمتدرب حتى هذه اللحظة")[1]

    assert "تأخير 45 يوماً" in available
    # واقعة مهمة سابعة لم تُكشف بعد: يعرفها المقيّم في القسم الأول لا هنا.
    assert "رسوم شحن وتخزين إضافية" not in available


# ------------------------------------------------------------ سلامة الإسقاط


def test_the_delivery_projection_is_a_whitelist_not_an_exclusion():
    """حقل جديد على المهمة يجب ألا يخرج تلقائياً.

    نضيف حقلاً وهمياً على نموذج المهمة المحمَّل ونتأكد أنه لا يظهر — القائمة
    البيضاء تعني أن الحقل الجديد صامت حتى يُكتب اسمه في الإسقاط.
    """
    simulation = store.load("builtin")
    projected = store.delivery_mission_of(simulation, 1)

    assert set(projected) == {"id", "day", "title", "simulation_id", "email", "attachments"}
    assert set(projected["email"]) == {"from", "subject", "body", "attachments"}
    assert all(set(doc) == set(store.PUBLIC_DOCUMENT_FIELDS) for doc in projected["attachments"])
