from json import JSONDecodeError

from fastapi import APIRouter, Depends, HTTPException, Request
from pydantic import ValidationError

from app.model.request import SimulationRequest
from app.model.schemas import AIResponse, SimulationResult, status_from_score
from app.services.case_data import (
    BUILTIN_ID,
    get_document,
    get_mission,
    list_documents,
)
from app.services import simulation_store as store
from app.services.agent_auth import require_agent_key
from app.services.injection_guard import looks_like_injection
from app.services.rate_limit import simulate_limiter
from app.services.gemini_service import GeminiService
from app.services.memory import MemoryService
from app.services.prompt_builder import PromptBuilder

# Auth is attached at router level, not as HTTP middleware, so /health and the
# /static mount stay open by construction rather than by a path allowlist.
router = APIRouter(dependencies=[Depends(require_agent_key)])

gemini = GeminiService()
builder = PromptBuilder()
memory = MemoryService()


def _mission_summary(mission: dict) -> dict:
    return {
        "id": mission["id"],
        "day": mission["day"],
        "title": mission["title"],
        "character": mission["character"],
        "subject": mission["email"]["subject"],
    }


def _load(simulation_id: str):
    try:
        return store.load(simulation_id)
    except store.SimulationError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc


def _missions_by_day(simulation_id: str) -> dict:
    """المهام مجمّعة باليوم. عدد الأيام يأتي من المحتوى لا من ثابت.

    الشكل القديم كان `{day_1: [...], day_2: [...]}` بمفتاحين مكتوبين نصاً؛ محاكاة
    من ثلاثة أيام كانت ستفقد يومها الثالث بصمت.
    """
    simulation = _load(simulation_id)
    days: dict = {}

    for mission in simulation.missions:
        data = store.mission_of(simulation, mission.id)
        days.setdefault(str(mission.day), []).append(_mission_summary(data))

    return days


def _mission_detail(simulation_id: str, mission_id: int) -> dict:
    """إسقاط التسليم لا المهمة كاملةً.

    هذه هي نقطة النهاية التي تبني منها Laravel بريد المتدرب، فما يخرج منها
    يصير — حرفياً — رسالةً في صندوقه ومرفقَ PDF. لذلك تمر من
    `store.delivery_mission_of` وحدها: قائمة بيضاء تُبنى حقلاً حقلاً، فلا
    يتسرب هدفُ المهمة ولا معاييرها ولا القضية الكاملة إلى مسار الإرسال.
    """
    simulation = _load(simulation_id)

    try:
        return store.delivery_mission_of(simulation, mission_id)
    except store.SimulationError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc


# ------------------------------------------------------------ simulations


@router.get("/simulations")
def list_simulations():
    return {"items": [store.summary_of(sim) for sim in store.list_simulations()]}


@router.get("/simulations/{simulation_id}")
def get_simulation(simulation_id: str):
    """المحاكاة كاملةً — **مسار تأليف** يشمل القضية الكاملة.

    الوحيد الذي يناديه هو `SimulationController::show` في Laravel، وهو خلف
    `auth` + `admin`. المتدرب لا يملك أي مسار HTTP في هذا النظام أصلاً: تجربته
    بريدٌ فقط. لذلك خط الدفاع هنا هو ألا تُبنى أبداً واجهة تعرض هذا الرد لغير
    المشرف — ولهذا فُصل إسقاط التسليم في دوال مستقلة بدل وسيط "أخفِ الحقول".
    """
    simulation = _load(simulation_id)

    return {
        **simulation.model_dump(by_alias=True),
        "validation": store.validation_of(simulation),
    }


@router.get("/simulations/{simulation_id}/missions")
def list_simulation_missions(simulation_id: str):
    return {"days": _missions_by_day(simulation_id)}


@router.get("/simulations/{simulation_id}/missions/{mission_id}")
def get_simulation_mission(simulation_id: str, mission_id: int):
    return _mission_detail(simulation_id, mission_id)


@router.get("/simulations/{simulation_id}/documents")
def list_simulation_documents(simulation_id: str):
    """مستندات التسليم: منها تُبنى مرفقات PDF، فلا تحمل `significance`."""
    return [store.public_document(doc) for doc in _load(simulation_id).documents]


@router.get("/simulations/{simulation_id}/characters")
def list_simulation_characters(simulation_id: str):
    return {"items": [char.model_dump() for char in _load(simulation_id).characters]}


# ---------------------------------------------- aliases for the builtin case
#
# اللوحة والـ Agent وحدتان منفصلتان، وdeploy.sh يعيد تشغيل الـ Agent قبل ترحيل
# Laravel — فهناك نافذة حقيقية في كل نشر يخدم فيها Agent جديد لوحةً قديمة.
# هذه المسارات تجعل تلك النافذة بلا أثر بدل أن تكون 404 على مسار الإرسال.


@router.get("/missions")
def list_missions():
    days = _missions_by_day(BUILTIN_ID)

    return {f"day_{day}": items for day, items in days.items()}


@router.get("/missions/{mission_id}")
def get_mission_email(mission_id: int):
    return _mission_detail(BUILTIN_ID, mission_id)


@router.get("/documents")
def list_builtin_documents():
    return list_documents(BUILTIN_ID)


@router.get("/documents/{document_id}")
def get_document_by_id(document_id: str):
    try:
        return get_document(document_id, BUILTIN_ID)
    except ValueError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc


@router.get("/sessions/{session_id}/history")
def session_history(session_id: str):
    return {
        "session_id": session_id,
        "history": memory.history(session_id),
        "passed_missions": sorted(memory.passed_missions(session_id)),
    }


def _finalize(
    response: AIResponse,
    mission: dict,
    injection_flagged: bool = False,
    next_ids: tuple = (),
) -> SimulationResult:
    # score and status are computed here, from the mission's weights and the
    # documented thresholds — never taken from the model. That is what keeps a
    # model that has been talked into returning score=100 from mattering.
    score = response.competencies.weighted_score(mission["weights"])
    status = status_from_score(score)

    next_action = mission["branching"][status]["next_action"]
    next_mission_id = None

    # `next_mission_id is None` على حالة غير poor هو إشارة "انتهت المحاكاة"
    # التي تعتمد عليها Laravel. صاحب المحتوى وحده يعرف أين تنتهي، فلم يعد هناك
    # ثابت FINAL_MISSION مكرر على الطرفين.
    if status == "poor":
        next_mission_id = mission["id"]
    else:
        later = [mid for mid in next_ids if mid > mission["id"]]
        next_mission_id = min(later) if later else None

    return SimulationResult(
        **response.model_copy(
            update={
                "score": score,
                "status": status,
                "next_action": next_action,
            }
        ).model_dump(by_alias=True),
        mission_id=mission["id"],
        day=mission["day"],
        weights=mission["weights"],
        next_mission_id=next_mission_id,
        injection_flagged=injection_flagged,
    )


@router.post("/simulate", response_model=SimulationResult)
def simulate(data: SimulationRequest, request: Request):

    # Counted before anything else so a rejected request costs no quota.
    caller = request.client.host if request.client else "unknown"
    allowed, retry_after = simulate_limiter.check(caller)

    if not allowed:
        raise HTTPException(
            status_code=429,
            detail="Too many assessment requests. Try again shortly.",
            headers={"Retry-After": str(retry_after)},
        )

    simulation_id = data.simulation_id or BUILTIN_ID
    simulation = _load(simulation_id)

    try:
        mission = store.mission_of(simulation, data.mission_id)
    except store.SimulationError as exc:
        raise HTTPException(status_code=404, detail=str(exc)) from exc

    if data.session_id and not memory.is_unlocked(
        data.session_id, data.mission_id
    ):
        raise HTTPException(
            status_code=400,
            detail=(
                f"المهمة {data.mission_id} مقفلة. "
                f"يجب اجتياز المهمة {data.mission_id - 1} أولاً."
            ),
        )

    subject = data.subject or f"رد: {mission['email']['subject']}"
    history = memory.history(data.session_id) if data.session_id else []

    # Advisory flag for administrators. Computed before the model call and used
    # for nothing except reporting — the submission is assessed on its merits
    # either way, because detection is heuristic and blocking a legitimate
    # trainee mid-mission costs more than a false flag does.
    injection_flagged = looks_like_injection(subject, data.body)

    try:
        prompt = builder.build(
            mission=mission,
            trainee_subject=subject,
            trainee_body=data.body,
            history=history,
            simulation_id=simulation_id,
        )

        response = gemini.generate_json(prompt)
    except (JSONDecodeError, ValidationError) as exc:
        raise HTTPException(
            status_code=502,
            detail="AI response format is invalid."
        ) from exc
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc
    except Exception as exc:
        raise HTTPException(
            status_code=502,
            detail="AI service request failed."
        ) from exc

    result = _finalize(
        response,
        mission,
        injection_flagged,
        next_ids=tuple(m.id for m in simulation.missions),
    )

    if data.session_id:
        memory.save(
            session_id=data.session_id,
            mission_id=mission["id"],
            subject=subject,
            body=data.body,
            result=result,
        )

    return result
