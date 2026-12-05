"""تأليف المحاكاة — إنشاء وتحرير الطاقم والمستندات والمهام والنشر.

مسارات داخلية (خدمة إلى خدمة) يستدعيها Laravel المصادَق عليه؛ الـ Agent لا
يصادق مستخدماً نهائياً أبداً، ولهذا يصل `updated_by` من الوسيط كبيانات عرض
وتدقيق لا كمدخل صلاحية.

كل كتابة تحمل `revision` — رقم النسخة التي فُتح عليها المحرر. عدم تطابقه يعني
أن مشرفاً آخر حفظ في الأثناء، فنرفض بـ 409 ولا نمسّ الملف.
"""

import logging
from typing import List, Optional

from fastapi import APIRouter, Depends, HTTPException
from pydantic import BaseModel, Field, ValidationError

from app.model.simulation import (
    BranchDoc,
    CharacterDoc,
    DocumentDoc,
    FullCaseDoc,
    MAX_MISSIONS,
    MissionDoc,
    MissionEmailDoc,
    SimulationDoc,
    mission_gaps,
    publish_gaps,
)
from app.services.agent_auth import require_agent_key
from app.services import simulation_store as store

log = logging.getLogger(__name__)

router = APIRouter(
    prefix="/admin/simulations",
    tags=["admin"],
    dependencies=[Depends(require_agent_key)],
)


# ------------------------------------------------------------------ payloads


class WriteIn(BaseModel):
    revision: Optional[int] = None
    updated_by: Optional[str] = Field(default=None, max_length=200)


class SimulationIn(WriteIn):
    name: str = Field(..., min_length=1, max_length=200)
    description: str = Field(default="", max_length=2000)


class SimulationPatchIn(WriteIn):
    name: Optional[str] = Field(default=None, min_length=1, max_length=200)
    description: Optional[str] = Field(default=None, max_length=2000)


class CharacterIn(WriteIn):
    key: Optional[str] = Field(default=None, max_length=40)
    name: Optional[str] = Field(default=None, max_length=120)
    role: Optional[str] = Field(default=None, max_length=200)
    personality: Optional[List[str]] = None
    signature: Optional[str] = Field(default=None, max_length=500)
    mailbox: Optional[str] = Field(default=None, max_length=200)


class DocumentIn(WriteIn):
    id: Optional[str] = Field(default=None, max_length=60)
    title: Optional[str] = Field(default=None, max_length=200)
    content: Optional[str] = None
    significance: Optional[str] = None


class MissionIn(WriteIn):
    day: Optional[int] = Field(default=None, ge=1)
    character: Optional[str] = Field(default=None, max_length=40)
    title: Optional[str] = Field(default=None, max_length=200)
    subject: Optional[str] = Field(default=None, max_length=300)
    body: Optional[str] = None
    attachments: Optional[List[str]] = None
    goal: Optional[str] = Field(default=None, max_length=2000)
    revealed_facts: Optional[List[str]] = None
    expected_behaviors: Optional[List[str]] = None
    critical_mistakes: Optional[List[str]] = None
    evaluation: Optional[List[str]] = None
    weights: Optional[dict] = None
    branching: Optional[dict] = None


class FullCaseIn(WriteIn):
    """تعديل جزئي للقضية الكاملة: ما لم يُرسَل لا يُمَس.

    الأنواع هنا فضفاضة عمداً (`List[dict]`)، والتحقق الحقيقي يقع في
    :class:`FullCaseDoc` عبر `_rebuild` — نموذج تحقق واحد لا اثنان يفترقان
    بصمت، ورسالته العربية هي التي تصل المحرر.
    """

    summary: Optional[str] = None
    background: Optional[str] = None
    parties: Optional[List[dict]] = None
    timeline: Optional[List[dict]] = None
    facts: Optional[List[dict]] = None
    legal_issues: Optional[List[str]] = None
    applicable_laws: Optional[List[str]] = None
    key_clauses: Optional[List[str]] = None
    evidence: Optional[List[str]] = None
    legal_analysis: Optional[str] = None
    correct_position: Optional[str] = None
    claims: Optional[List[str]] = None
    defenses: Optional[List[str]] = None
    risks: Optional[List[str]] = None
    strategy: Optional[str] = None
    expected_resolution: Optional[str] = None
    common_mistakes: Optional[List[str]] = None


FULL_CASE_FIELDS = tuple(FullCaseDoc.model_fields)


class OrderIn(WriteIn):
    order: List[int]


class DuplicateIn(WriteIn):
    name: str = Field(..., min_length=1, max_length=200)


# ------------------------------------------------------------------ helpers


def _view(simulation: SimulationDoc) -> dict:
    return {
        **simulation.model_dump(by_alias=True),
        "validation": store.validation_of(simulation),
    }


def _load(sim_id: str) -> SimulationDoc:
    try:
        return store.load(sim_id)
    except store.SimulationError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc


def _load_writable(sim_id: str) -> SimulationDoc:
    """يرفض القضية المدمجة عند مدخل المسار لا عند الحفظ.

    الرفض المتأخر يمرّ أولاً بمدققات المحتوى، فيرى المشرف "بيانات غير صالحة"
    على محاولة تعديل قضية مقروءة فقط — رسالة تصف العَرَض لا السبب.
    """
    simulation = _load(sim_id)

    if simulation.builtin:
        raise HTTPException(status_code=409, detail=str(store.ReadOnlyError()))

    return simulation


def _guard_name(name: str, ignore_id: Optional[str] = None) -> None:
    """الاسم فريد: المشرف يختار المحاكاة بالاسم عند تسجيل متدرب، واسمان
    متطابقان يعنيان إسناد متدرب إلى قضية لم يقصدها."""
    for other in store.list_simulations():
        if other.id != ignore_id and other.name.strip() == name.strip():
            raise HTTPException(status_code=409, detail=f"يوجد محاكاة بالاسم «{name}» بالفعل.")


def _persist(simulation: SimulationDoc, payload: WriteIn, action: str) -> dict:
    try:
        saved = store.save(
            simulation,
            expected_revision=payload.revision,
            updated_by=payload.updated_by,
        )
    except store.StaleRevisionError as exc:
        raise HTTPException(
            status_code=409,
            detail=str(exc),
            headers={"X-Current-Revision": str(exc.current_revision)},
        ) from exc
    except store.ReadOnlyError as exc:
        raise HTTPException(status_code=409, detail=str(exc)) from exc
    except ValidationError as exc:
        raise HTTPException(status_code=422, detail=_first_message(exc)) from exc
    except store.SimulationError as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc

    # سجلٌّ لا تأريخ نسخ: يجيب عن "هل عُدِّلت هذه المهمة أثناء الدورة؟" وهو
    # السؤال الذي تصير درجةُ متدربٍ بلا جوابه غير قابلة للقراءة.
    log.info(
        "simulation %s %s by %s (revision %s)",
        saved.id, action, payload.updated_by or "unknown", saved.revision,
    )

    return _view(saved)


def _first_message(exc: ValidationError) -> str:
    for error in exc.errors():
        message = error.get("msg", "")
        return message.removeprefix("Value error, ")

    return "بيانات غير صالحة."


def _rebuild(simulation: SimulationDoc, **changes) -> SimulationDoc:
    """يعيد بناء المستند كاملاً فيمر بكل مدققات النموذج.

    التعديل الموضعي على قائمة داخل النموذج يتخطى مدققات المستوى الأعلى — مثل
    "صندوق بريد واحد لشخصيتين" — فيُحفظ ما لا يجوز حفظه.
    """
    data = simulation.model_dump(by_alias=True)
    data.update(changes)

    try:
        return SimulationDoc(**data)
    except ValidationError as exc:
        raise HTTPException(status_code=422, detail=_first_message(exc)) from exc


def _refuse_incomplete_when_published(
    simulation: SimulationDoc, mission: MissionDoc
) -> None:
    """محاكاة منشورة لا تقبل مهمة ناقصة (FR-014a).

    المسودة تقبل النقص عمداً: المهمة خمسة عشر حقلاً، ومشرفٌ قوطع في منتصفها
    يجب ألا يخسر ما كتب. المنشورة يجري عليها متدربون الآن، فنقصٌ فيها يعني
    بريداً بلا موضوع أو تقييماً بلا معايير.
    """
    if simulation.state != "published":
        return

    gaps = mission_gaps(mission, simulation)

    if gaps:
        raise HTTPException(
            status_code=422,
            detail="لا يمكن ترك مهمة ناقصة في محاكاة منشورة.",
            headers={"X-Gap-Count": str(len(gaps))},
        )


# ------------------------------------------------------------------ catalog


@router.get("")
def list_simulations():
    return {"items": [store.summary_of(sim) for sim in store.list_simulations()]}


@router.get("/legacy-overrides")
def legacy_overrides():
    """هل نتجت محاكاة عن ترحيل تعديلات الرسائل القديمة؟ (خطوة الانتقال)"""
    sim_id = "builtin-customized"

    return {"simulation_id": sim_id if store.exists(sim_id) else None}


@router.get("/{sim_id}")
def get_simulation(sim_id: str):
    return _view(_load(sim_id))


@router.post("", status_code=201)
def create_simulation(payload: SimulationIn):
    _guard_name(payload.name)

    simulation = SimulationDoc(
        id=store.next_slug(),
        name=payload.name,
        description=payload.description,
        state="draft",
    )

    return _persist(simulation, payload, "created")


@router.put("/{sim_id}")
def update_simulation(sim_id: str, payload: SimulationPatchIn):
    simulation = _load_writable(sim_id)

    if payload.name is not None:
        _guard_name(payload.name, ignore_id=sim_id)
        simulation.name = payload.name

    if payload.description is not None:
        simulation.description = payload.description

    return _persist(simulation, payload, "renamed")


@router.delete("/{sim_id}")
def delete_simulation(sim_id: str):
    _load_writable(sim_id)

    try:
        store.delete(sim_id)
    except store.ReadOnlyError as exc:
        raise HTTPException(status_code=409, detail=str(exc)) from exc
    except store.SimulationError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc

    log.info("simulation %s deleted", sim_id)

    return {"deleted": sim_id}


@router.post("/{sim_id}/duplicate", status_code=201)
def duplicate_simulation(sim_id: str, payload: DuplicateIn):
    """نسخة عميقة من أي محاكاة — والطريق الوحيد لتعديل القضية المدمجة."""
    source = _load(sim_id)
    _guard_name(payload.name)

    copy = source.model_copy(deep=True)
    copy.id = store.next_slug()
    copy.name = payload.name
    copy.state = "draft"
    copy.builtin = False
    copy.revision = 1
    copy.created_at = None

    return _persist(copy, WriteIn(revision=None, updated_by=payload.updated_by), "duplicated")


# ------------------------------------------------------------------ publish


@router.post("/{sim_id}/publish")
def publish(sim_id: str, payload: WriteIn):
    simulation = _load_writable(sim_id)
    gaps = publish_gaps(simulation)

    if gaps:
        # كل الثغرات لا أولها: مشرف يُخبَر بعطل واحد في كل محاولة يكتشف الرابع
        # بعد أربع محاولات.
        raise HTTPException(
            status_code=422,
            detail={"detail": "لا يمكن نشر المحاكاة.", "gaps": gaps},
        )

    simulation.state = "published"

    return _persist(simulation, payload, "published")


@router.post("/{sim_id}/unpublish")
def unpublish(sim_id: str, payload: WriteIn):
    simulation = _load_writable(sim_id)
    simulation.state = "draft"

    return _persist(simulation, payload, "unpublished")


# ------------------------------------------------------------------ full case


@router.put("/{sim_id}/full-case")
def update_full_case(sim_id: str, payload: FullCaseIn):
    """القضية الكاملة تُحرَّر ككتلة واحدة، لا حقلاً حقلاً بمسار لكل قائمة.

    الوقائع والأطراف والتسلسل الزمني قوائم يحرّرها المشرف مجتمعةً في شاشة
    واحدة؛ إعطاء كل واحدة مسار CRUD خاصاً بها كان سيضيف تسعة مسارات تفعل ما
    يفعله مسار واحد، ويجعل حفظ شاشةٍ واحدة تسعَ كتاباتٍ لكل منها رقم نسخة.
    """
    simulation = _load_writable(sim_id)
    case = simulation.model_dump(by_alias=True)["full_case"]

    for field in FULL_CASE_FIELDS:
        value = getattr(payload, field)

        if value is not None:
            case[field] = value

    return _persist(_rebuild(simulation, full_case=case), payload, "full case updated")


# ------------------------------------------------------------------ characters


@router.post("/{sim_id}/characters", status_code=201)
def add_character(sim_id: str, payload: CharacterIn):
    simulation = _load_writable(sim_id)

    if not payload.key or not payload.name or not payload.mailbox:
        raise HTTPException(
            status_code=422, detail="معرّف الشخصية واسمها وصندوقها مطلوبة."
        )

    characters = simulation.model_dump(by_alias=True)["characters"]
    characters.append({
        "key": payload.key,
        "name": payload.name,
        "role": payload.role or "",
        "personality": payload.personality or [],
        "signature": payload.signature or "",
        "mailbox": payload.mailbox,
    })

    return _persist(
        _rebuild(simulation, characters=characters), payload, "character added"
    )


@router.put("/{sim_id}/characters/{key}")
def update_character(sim_id: str, key: str, payload: CharacterIn):
    simulation = _load_writable(sim_id)
    characters = simulation.model_dump(by_alias=True)["characters"]
    target = next((c for c in characters if c["key"] == key), None)

    if target is None:
        raise HTTPException(status_code=404, detail=f"الشخصية {key} غير موجودة.")

    for field in ("name", "role", "personality", "signature", "mailbox"):
        value = getattr(payload, field)

        if value is not None:
            target[field] = value

    return _persist(
        _rebuild(simulation, characters=characters), payload, "character updated"
    )


@router.delete("/{sim_id}/characters/{key}")
def delete_character(sim_id: str, key: str, revision: Optional[int] = None):
    simulation = _load_writable(sim_id)

    users = [m.id for m in simulation.missions if m.character == key]

    if users:
        raise HTTPException(
            status_code=409,
            detail=f"لا يمكن حذف شخصية ترسل منها المهام: {', '.join(map(str, users))}.",
        )

    characters = [
        c for c in simulation.model_dump(by_alias=True)["characters"] if c["key"] != key
    ]

    return _persist(
        _rebuild(simulation, characters=characters),
        WriteIn(revision=revision),
        "character deleted",
    )


# ------------------------------------------------------------------ documents


@router.post("/{sim_id}/documents", status_code=201)
def add_document(sim_id: str, payload: DocumentIn):
    simulation = _load_writable(sim_id)

    if not payload.id or not payload.title:
        raise HTTPException(status_code=422, detail="معرّف المستند وعنوانه مطلوبان.")

    documents = simulation.model_dump(by_alias=True)["documents"]
    documents.append({
        "id": payload.id,
        "title": payload.title,
        "content": payload.content or "",
        "significance": payload.significance or "",
    })

    return _persist(
        _rebuild(simulation, documents=documents), payload, "document added"
    )


@router.put("/{sim_id}/documents/{doc_id}")
def update_document(sim_id: str, doc_id: str, payload: DocumentIn):
    simulation = _load_writable(sim_id)
    documents = simulation.model_dump(by_alias=True)["documents"]
    target = next((d for d in documents if d["id"] == doc_id), None)

    if target is None:
        raise HTTPException(status_code=404, detail=f"المستند {doc_id} غير موجود.")

    for field in ("title", "content", "significance"):
        value = getattr(payload, field)

        if value is not None:
            target[field] = value

    return _persist(
        _rebuild(simulation, documents=documents), payload, "document updated"
    )


@router.delete("/{sim_id}/documents/{doc_id}")
def delete_document(sim_id: str, doc_id: str, revision: Optional[int] = None):
    simulation = _load_writable(sim_id)

    users = [
        m.id for m in simulation.missions if doc_id in m.email.attachments
    ]

    if users:
        raise HTTPException(
            status_code=409,
            detail=f"لا يمكن حذف مستند مرفق بالمهام: {', '.join(map(str, users))}.",
        )

    documents = [
        d for d in simulation.model_dump(by_alias=True)["documents"] if d["id"] != doc_id
    ]

    return _persist(
        _rebuild(simulation, documents=documents),
        WriteIn(revision=revision),
        "document deleted",
    )


# ------------------------------------------------------------------ missions


def _apply_mission(target: dict, payload: MissionIn) -> dict:
    for field in (
        "day", "character", "title", "goal", "evaluation", "weights",
        "revealed_facts", "expected_behaviors", "critical_mistakes",
    ):
        value = getattr(payload, field)

        if value is not None:
            target[field] = value

    for field, key in (("subject", "subject"), ("body", "body"), ("attachments", "attachments")):
        value = getattr(payload, field)

        if value is not None:
            target["email"][key] = value

    if payload.branching is not None:
        target["branching"] = payload.branching

    return target


@router.post("/{sim_id}/missions", status_code=201)
def add_mission(sim_id: str, payload: MissionIn):
    simulation = _load_writable(sim_id)

    if len(simulation.missions) >= MAX_MISSIONS:
        raise HTTPException(
            status_code=422, detail=f"لا يمكن تجاوز {MAX_MISSIONS} مهمة في المحاكاة."
        )

    missions = simulation.model_dump(by_alias=True)["missions"]
    blank = MissionDoc(id=len(missions) + 1, email=MissionEmailDoc()).model_dump(by_alias=True)
    missions.append(_apply_mission(blank, payload))

    updated = _rebuild(simulation, missions=missions)
    _refuse_incomplete_when_published(updated, updated.missions[-1])

    return _persist(updated, payload, f"mission {blank['id']} added")


@router.put("/{sim_id}/missions/order")
def reorder_missions(sim_id: str, payload: OrderIn):
    """إعادة الترتيب تعيد الترقيم: المعرّف هو الموضع.

    حراسة "لا أحد في منتصف هذه المحاكاة" يفرضها Laravel قبل النداء — هو من
    يملك عدّ المتدربين.
    """
    simulation = _load(sim_id)
    by_id = {m.id: m.model_dump(by_alias=True) for m in simulation.missions}

    if sorted(payload.order) != sorted(by_id):
        raise HTTPException(
            status_code=422, detail="الترتيب يجب أن يشمل كل مهام المحاكاة مرة واحدة."
        )

    missions = []
    for position, mission_id in enumerate(payload.order, start=1):
        mission = by_id[mission_id]
        mission["id"] = position
        missions.append(mission)

    return _persist(_rebuild(simulation, missions=missions), payload, "missions reordered")


@router.put("/{sim_id}/missions/{mission_id}")
def update_mission(sim_id: str, mission_id: int, payload: MissionIn):
    simulation = _load_writable(sim_id)
    missions = simulation.model_dump(by_alias=True)["missions"]
    target = next((m for m in missions if m["id"] == mission_id), None)

    if target is None:
        raise HTTPException(status_code=404, detail=f"المهمة رقم {mission_id} غير موجودة.")

    _apply_mission(target, payload)

    updated = _rebuild(simulation, missions=missions)
    _refuse_incomplete_when_published(
        updated, next(m for m in updated.missions if m.id == mission_id)
    )

    return _persist(updated, payload, f"mission {mission_id} updated")


@router.delete("/{sim_id}/missions/{mission_id}")
def delete_mission(sim_id: str, mission_id: int, revision: Optional[int] = None):
    simulation = _load_writable(sim_id)
    remaining = [
        m.model_dump(by_alias=True) for m in simulation.missions if m.id != mission_id
    ]

    if len(remaining) == len(simulation.missions):
        raise HTTPException(status_code=404, detail=f"المهمة رقم {mission_id} غير موجودة.")

    for position, mission in enumerate(remaining, start=1):
        mission["id"] = position

    return _persist(
        _rebuild(simulation, missions=remaining),
        WriteIn(revision=revision),
        f"mission {mission_id} deleted",
    )
