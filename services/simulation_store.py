"""مخزن المحاكاة: ملف JSON لكل محاكاة، يُقرأ عند كل نداء لا عند الاستيراد.

**القراءة عند كل نداء متعمَّدة.** الشكل السابق (`MISSIONS = _load(...)` على مستوى
الوحدة) كان يعني أن أي تعديل على المحتوى لا يظهر إلا بإعادة تشغيل الخدمة — وهو
مقبول لملف يُحرَّر بـ git، ومستحيل لمحتوى يكتبه مشرف من اللوحة. الملف صغير
(عشرات الكيلوبايتات على الأكثر) وطبقة التخزين المؤقت الحقيقية هي ذاكرة
`AgentClient` في Laravel، فلا داعي لتخزين مؤقت هنا.

الكتابة ذرّية (tempfile + `os.replace`): انقطاعُ تيار في منتصف الكتابة يجب ألا
يترك محاكاةً نصفَ مكتوبة يقرأها بريدٌ مجدول.

نقطة الدمج الوحيدة للمحتوى الفعّال هي :func:`get_mission` في case_data، وهي
تمرّ من هنا — البريد المُرسَل وبرومبت التقييم يقرآن نفس النص (المبدأ #6).
"""

import json
import os
import re
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from typing import List, Optional

from app.model.simulation import SimulationDoc, publish_gaps

BASE = Path(__file__).parent.parent / "data"
SIMULATIONS_DIR = BASE / "simulations"

BUILTIN_ID = "builtin"

# المعرّف يصير اسم ملف. أي محرف خارج هذه المجموعة يفتح باب `../` — والمعرّف
# يصل من الشبكة عبر مسار Laravel.
SLUG_RE = re.compile(r"^[a-z0-9][a-z0-9-]{0,59}$")


class SimulationError(Exception):
    """خطأ يخص المحاكاة، برسالة عربية جاهزة للعرض."""


class StaleRevisionError(SimulationError):
    """كتابة مبنية على نسخة قديمة. الملف لم يُمَس."""

    def __init__(self, current_revision: int):
        self.current_revision = current_revision
        super().__init__("تم تعديل هذه المحاكاة من مكان آخر — أعد فتحها.")


class ReadOnlyError(SimulationError):
    """محاولة كتابة على القضية المدمجة."""

    def __init__(self):
        super().__init__(
            "القضية المدمجة للقراءة فقط — أنشئ نسخة منها لتعديلها."
        )


def _now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def validate_slug(sim_id: str) -> str:
    if not SLUG_RE.match(sim_id or ""):
        raise SimulationError(f"معرّف محاكاة غير صالح: {sim_id}")

    return sim_id


def _path(sim_id: str) -> Path:
    return SIMULATIONS_DIR / f"{validate_slug(sim_id)}.json"


# ---------------------------------------------------------------- builtin


def _load_json(name: str):
    with open(BASE / name, encoding="utf-8") as f:
        return json.load(f)


def _builtin() -> SimulationDoc:
    """القضية المدمجة معروضة كمحاكاة، من ملفاتها الأصلية.

    تُبنى عند كل نداء لا مرة واحدة، كبقية المحاكاة.

    `email.from` يُحفظ كما هو في missions.json ولا يُعاد اشتقاقه: نصّه الحرفي
    ("خالد <khalid@...>") يعمل منذ الإصدار الأول، وإعادة توليده من الشخصية
    تغيّر حالة أحرف العنوان في بريد فعلي بلا سبب.
    """
    characters = _load_json("characters.json")
    documents = _load_json("documents.json")
    missions = _load_json("missions.json")
    # ملف رابع: حقيقة القضية التي يعرفها المقيّم ولا يراها المتدرب. مفصول عن
    # documents.json لأن المستندات تُسلَّم PDF بينما هذا الملف لا يخرج أبداً —
    # وخلطهما في ملف واحد يجعل التسريب سطراً منسياً لا خطأ بنيوياً.
    full_case = _load_json("full_case.json")

    return SimulationDoc(
        id=BUILTIN_ID,
        name="نزاع عقد توريد — شركة الأفق للتجارة",
        description="القضية المدمجة التي تشحن مع المنتج.",
        state="published",
        builtin=True,
        revision=1,
        full_case=full_case,
        characters=[
            {
                "key": key,
                "name": char["name"],
                "role": char.get("role", ""),
                "personality": char.get("personality", []),
                "signature": char.get("signature", ""),
                "mailbox": char["email"],
            }
            for key, char in characters.items()
        ],
        documents=documents,
        missions=missions,
    )


# ---------------------------------------------------------------- reads


def exists(sim_id: str) -> bool:
    if sim_id == BUILTIN_ID:
        return True

    try:
        return _path(sim_id).exists()
    except SimulationError:
        return False


def load(sim_id: str) -> SimulationDoc:
    if sim_id == BUILTIN_ID:
        return _builtin()

    path = _path(sim_id)

    if not path.exists():
        raise SimulationError(f"المحاكاة {sim_id} غير موجودة.")

    with open(path, encoding="utf-8") as f:
        return SimulationDoc(**json.load(f))


def list_simulations() -> List[SimulationDoc]:
    """القضية المدمجة أولاً، ثم المكتوبة بالاسم — ترتيب ثابت لا يقفز في اللوحة."""
    authored = []

    if SIMULATIONS_DIR.exists():
        for path in sorted(SIMULATIONS_DIR.glob("*.json")):
            try:
                with open(path, encoding="utf-8") as f:
                    authored.append(SimulationDoc(**json.load(f)))
            except (json.JSONDecodeError, OSError, ValueError):
                # ملف تالف يجب ألا يُخفي بقية الكتالوج عن المشرف.
                continue

    authored.sort(key=lambda sim: sim.name)

    return [_builtin(), *authored]


def next_slug(name_hint: str = "sim") -> str:
    """معرّف حر لمحاكاة جديدة. الاسم العربي لا يصلح اسم ملف، فالترقيم أصدق."""
    used = set()

    if SIMULATIONS_DIR.exists():
        used = {path.stem for path in SIMULATIONS_DIR.glob("*.json")}

    index = 1
    while f"sim-{index}" in used:
        index += 1

    return f"sim-{index}"


# ---------------------------------------------------------------- writes


def save(
    simulation: SimulationDoc,
    expected_revision: Optional[int] = None,
    updated_by: Optional[str] = None,
) -> SimulationDoc:
    """يكتب المحاكاة ذرّياً بعد التحقق من النسخة.

    `expected_revision` هو رقم النسخة التي فُتح عليها المحرر. عدم تطابقه يعني
    أن مشرفاً آخر حفظ في الأثناء: نرفض ولا نمس الملف. آخر-من-يكتب-يفوز هنا
    يعني مهمةً كاملة تُمحى بلا أي خطأ على أي من الشاشتين.
    """
    if simulation.builtin or simulation.id == BUILTIN_ID:
        raise ReadOnlyError()

    validate_slug(simulation.id)
    path = _path(simulation.id)

    if path.exists():
        current = load(simulation.id)

        if expected_revision is not None and expected_revision != current.revision:
            raise StaleRevisionError(current.revision)

        simulation.revision = current.revision + 1
        simulation.created_at = current.created_at
    else:
        simulation.revision = 1
        simulation.created_at = simulation.created_at or _now()

    simulation.updated_at = _now()

    if updated_by:
        simulation.updated_by = updated_by

    SIMULATIONS_DIR.mkdir(parents=True, exist_ok=True)

    fd, tmp = tempfile.mkstemp(dir=SIMULATIONS_DIR, prefix=".sim_", suffix=".tmp")

    try:
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            json.dump(
                simulation.model_dump(by_alias=True, exclude_none=False),
                f,
                ensure_ascii=False,
                indent=2,
            )

        os.replace(tmp, path)
    except BaseException:
        if os.path.exists(tmp):
            os.unlink(tmp)
        raise

    return simulation


def delete(sim_id: str) -> None:
    if sim_id == BUILTIN_ID:
        raise ReadOnlyError()

    path = _path(sim_id)

    if not path.exists():
        raise SimulationError(f"المحاكاة {sim_id} غير موجودة.")

    os.unlink(path)


# ---------------------------------------------------------------- projections


def character_of(simulation: SimulationDoc, key: str) -> Optional[dict]:
    for char in simulation.characters:
        if char.key == key:
            return char.model_dump()

    return None


def render_from(simulation: SimulationDoc, mission) -> str:
    """سطر المرسِل: المحفوظ إن وُجد (القضية المدمجة)، وإلا مُشتقّ من الشخصية.

    الاشتقاق هو ما يجعل قاعدة "لا عنوان حرّ" بنيويةً لا تحققاً: لا يوجد حقل
    يكتب فيه المشرف عنواناً أصلاً (FR-015).
    """
    if mission.email.from_:
        return mission.email.from_

    char = character_of(simulation, mission.character)

    if not char:
        return ""

    return f"{char['name']} <{char['mailbox']}>"


def mission_of(simulation: SimulationDoc, mission_id: int) -> dict:
    """المهمة كما يراها بقية النظام: dict ببريد فعّال ومرسِل مُحلّ."""
    for mission in simulation.missions:
        if mission.id == mission_id:
            data = mission.model_dump(by_alias=True)
            data["email"]["from"] = render_from(simulation, mission)

            return data

    raise SimulationError(f"المهمة رقم {mission_id} غير موجودة.")


def final_mission_id(simulation: SimulationDoc) -> Optional[int]:
    return max((m.id for m in simulation.missions), default=None)


# ------------------------------------------------- إسقاطات التسليم (لا أسرار)
#
# كل ما يمر من هنا قد ينتهي في صندوق المتدرب: النص يصير بريداً، والمستند يصير
# PDF مرفقاً. فالقاعدة أن هذه الدوال **تبني القاموس حقلاً حقلاً** ولا تُسقط
# الحقول السرية من نموذج كامل: `model_dump(exclude=...)` يعني أن كل حقل جديد
# يُضاف للنموذج لاحقاً يخرج افتراضياً حتى يتذكر أحدهم استثناءه — وهو تسريب
# ينتظر إضافةَ حقل. القائمة البيضاء تعكس الاتجاه: الجديد لا يخرج حتى يُكتب هنا.

PUBLIC_DOCUMENT_FIELDS = ("id", "title", "content")


def public_document(doc) -> dict:
    """المستند كما يُسلَّم: عنوان ونص فقط. `significance` معرفةُ مقيّم لا مرفق."""
    return {field: getattr(doc, field) for field in PUBLIC_DOCUMENT_FIELDS}


def delivery_mission_of(simulation: SimulationDoc, mission_id: int) -> dict:
    """ما تحتاجه Laravel لإرسال بريد هذه المهمة، ولا شيء غيره.

    لا `goal` ولا `evaluation` ولا `weights` ولا `branching` ولا
    `revealed_facts` — ولا القضية الكاملة بطبيعة الحال. Laravel لا تستعمل من
    هذا الرد إلا `email` و`attachments` (SimulationEngine::queueMissionEmail
    وrefreshMissionContent)، وما لا يُستعمل لا يُرسَل: صفّ outbox يُخزَّن في
    قاعدة بيانات وتعرضه اللوحة، فكل حقل زائد يعبر هذا الحد يصير نسخةً ثانية
    من سرٍّ لا تملك Laravel حراسته.
    """
    mission = mission_of(simulation, mission_id)
    by_id = {doc.id: doc for doc in simulation.documents}

    return {
        "id": mission["id"],
        "day": mission["day"],
        "title": mission["title"],
        "simulation_id": simulation.id,
        "email": {
            "from": mission["email"]["from"],
            "subject": mission["email"]["subject"],
            "body": mission["email"]["body"],
            "attachments": list(mission["email"].get("attachments", [])),
        },
        "attachments": [
            public_document(by_id[doc_id])
            for doc_id in mission["email"].get("attachments", [])
            if doc_id in by_id
        ],
    }


def validation_of(simulation: SimulationDoc) -> dict:
    gaps = publish_gaps(simulation)

    return {"publishable": not gaps, "gaps": gaps}


def summary_of(simulation: SimulationDoc) -> dict:
    return {
        "id": simulation.id,
        "name": simulation.name,
        "description": simulation.description,
        "state": simulation.state,
        "builtin": simulation.builtin,
        "revision": simulation.revision,
        "updated_at": simulation.updated_at,
        "updated_by": simulation.updated_by,
        "mission_count": len(simulation.missions),
        "document_count": len(simulation.documents),
        "character_count": len(simulation.characters),
        # عدّادان لا محتوى: الكتالوج يحتاج أن يقول "هذه القضية لها حقيقة
        # مكتوبة" دون أن يحمل حرفاً منها.
        "has_full_case": bool(simulation.full_case.summary.strip()),
        "fact_count": len(simulation.full_case.facts),
        "publishable": not publish_gaps(simulation),
    }
