"""شكل المحاكاة التي يكتبها المشرف، وقواعد التحقق منها.

التحقق هنا على مستويين متعمَّدين:

* **قواعد الحفظ** (هذا الملف، عبر pydantic): تُطبَّق على كل كتابة — الحدود،
  وتطابق مجموع الأوزان، وصحة المراجع. لا يمكن حفظ قيمة خاطئة أبداً.
* **قواعد النشر** (:func:`publish_gaps`): تُطبَّق عند النشر فقط — اكتمال الحقول.
  مسودة ناقصة تُحفظ عمداً: المهمة الواحدة فيها خمسة عشر حقلاً، ومشرفٌ قوطع في
  منتصفها يجب ألا يخسر ما كتبه (FR-014). المنشورة لا تقبل نقصاً (FR-014a).

طبقتا المعلومات
---------------

المحاكاة تحمل طبقتين لا تختلطان:

* :class:`FullCaseDoc` — **حقيقة القضية كاملةً، سرّية**. يعرفها الـ Agent من
  اللحظة الأولى: الوقائع والأطراف والوقائع الخفية والتحليل والموقف الصحيح
  والحل المتوقع. لا تصل المتدرب بأي طريق (بريد، مرفق، رد شخصية).
* :class:`MissionDoc` — **الواجهة المتحكَّم بها**. المهمة لا تنسخ القضية، بل
  *تشير* إلى ما تكشفه منها: `email.attachments` للمستندات، و`revealed_facts`
  لمعرّفات الوقائع. ما لم تكشفه مهمةٌ حتى الآن لا يعرفه المتدرب — والتقييم
  ملزَم بذلك (انظر prompt_builder).

لذلك لا يوجد نسخٌ للقضية داخل المهمة: مصدر الحقيقة واحد، والمهمة مرجعٌ إليه.
"""

from typing import Dict, List, Optional

from pydantic import BaseModel, ConfigDict, Field, field_validator, model_validator

from app.model.schemas import COMPETENCY_KEYS

# حدود مقصودة لا تعسفية: 30 مهمة أربعة أضعاف القضية المدمجة وتبقى دون سقف
# unsignedTinyInteger (255) في عمودَي attempts/outbox_emails، و12000 محرف هو
# نفس الحد الذي تفرضه اللوحة على نص الرد الوارد — رقم واحد يحكم الاتجاهين.
MAX_MISSIONS = 30
MAX_DOCUMENTS = 15
MAX_BODY_CHARS = 12000

# حدود القضية الكاملة. الأرقام سخيّة عمداً: القضية الكاملة تدخل البرومبت مرة
# واحدة لكل تقييم، وتضييقها يدفع المشرف إلى حشو كل شيء في حقل نصّي واحد —
# وهو بالضبط ما تحاول هذه البنية منعه. السقف موجود لئلا يبتلع ملفٌ واحد
# نافذة السياق كلها فيسقط التقييم بخطأ من المزوّد لا برسالة مفهومة.
MAX_FACTS = 60
MAX_PARTIES = 20
MAX_TIMELINE = 60
MAX_LIST_ITEMS = 40
MAX_LINE_CHARS = 1500

WEIGHT_TOLERANCE = 0.001

STATES = ("draft", "published")


class CharacterDoc(BaseModel):
    """شخصية تخص هذه المحاكاة وحدها، مربوطة بصندوق بريد مُهيَّأ مسبقاً.

    هوية الشخصية محتوى (يملكه الـ Agent)، والصندوق نقل (يملكه Laravel). لذلك
    `mailbox` يُتحقق منه في Laravel مقابل config/mailboxes.php ولا تُكرَّر
    الخريطة هنا.
    """

    key: str = Field(..., min_length=1, max_length=40)
    name: str = Field(..., min_length=1, max_length=120)
    role: str = Field(default="", max_length=200)
    personality: List[str] = Field(default_factory=list)
    signature: str = Field(default="", max_length=500)
    mailbox: str = Field(..., min_length=3, max_length=200)

    @field_validator("mailbox")
    @classmethod
    def normalize_mailbox(cls, value: str) -> str:
        # يُطبَّع هنا مرة واحدة: البحث في خريطة الصناديق بحروف صغيرة، والـ Agent
        # كتب تاريخياً "Abdullah@..." بينما المفاتيح صغيرة.
        return value.strip().lower()


class DocumentDoc(BaseModel):
    """مستند القضية: نصٌّ يصل المتدرب PDF، ودلالةٌ لا تصله أبداً.

    `significance` هي "ماذا يعني هذا المستند في القضية" — أي الجزء من معرفة
    الـ Agent المتعلق بهذا المستند بعينه. تُحذف من كل إسقاط تسليم
    (`simulation_store.public_document`) لأن المستند نفسه يُرسَل إلى المتدرب.
    """

    id: str = Field(..., min_length=1, max_length=60)
    title: str = Field(..., min_length=1, max_length=200)
    content: str = Field(default="", max_length=MAX_BODY_CHARS)
    significance: str = Field(default="", max_length=MAX_BODY_CHARS)


# ------------------------------------------------------------------ القضية الكاملة


class CasePartyDoc(BaseModel):
    key: str = Field(default="", max_length=40)
    name: str = Field(..., min_length=1, max_length=120)
    role: str = Field(default="", max_length=200)
    description: str = Field(default="", max_length=MAX_LINE_CHARS)


class CaseEventDoc(BaseModel):
    """حدث في التسلسل الزمني. التاريخ نصٌّ حر عمداً: الملفات السعودية تخلط
    الهجري بالميلادي، وتحويلها إلى نوع تاريخ يعني فقدان ما كُتب في المستند."""

    date: str = Field(default="", max_length=60)
    event: str = Field(..., min_length=1, max_length=MAX_LINE_CHARS)


class CaseFactDoc(BaseModel):
    """واقعة من وقائع القضية، بمعرّف تشير إليه المهمة عند كشفها.

    المعرّف هو ما يجعل الكشف مرجعاً لا نسخاً: المهمة تكتب
    `revealed_facts: ["delivery_delay"]` ولا تعيد كتابة نص الواقعة، فيبقى
    مصدر الحقيقة واحداً ولا يتفرّع نصّان لواقعة واحدة.

    `hidden=True` تعني واقعة لا يجوز أن يعرفها المتدرب في هذه المحاكاة إطلاقاً
    (ما يخفيه العميل مثلاً). النشر يرفض مهمةً تحاول كشفها — وإلا صار الحقل
    زينةً يخالفها المحتوى.
    """

    id: str = Field(..., min_length=1, max_length=60)
    text: str = Field(..., min_length=1, max_length=MAX_LINE_CHARS)
    hidden: bool = False


class FullCaseDoc(BaseModel):
    """حقيقة القضية كاملةً — للـ Agent وحده.

    كل حقل هنا سرّي بالتعريف: لا مسار تسليم واحد يقرأ هذا النموذج
    (انظر `simulation_store.delivery_mission_of` و`public_document`)، والاختبار
    `tests/test_full_case_privacy.py` يثبّت ذلك.

    الحقول كلها اختيارية بشكل الحفظ: مسودةٌ تُكتب على دفعات لا يجوز أن تُرفض
    لأن "الدفوع المحتملة" لم تُكتب بعد. النشر وحده يطلب حداً أدنى (summary).
    """

    summary: str = Field(default="", max_length=MAX_BODY_CHARS)
    background: str = Field(default="", max_length=MAX_BODY_CHARS)
    parties: List[CasePartyDoc] = Field(default_factory=list)
    timeline: List[CaseEventDoc] = Field(default_factory=list)
    facts: List[CaseFactDoc] = Field(default_factory=list)
    legal_issues: List[str] = Field(default_factory=list)
    applicable_laws: List[str] = Field(default_factory=list)
    key_clauses: List[str] = Field(default_factory=list)
    evidence: List[str] = Field(default_factory=list)
    legal_analysis: str = Field(default="", max_length=MAX_BODY_CHARS)
    correct_position: str = Field(default="", max_length=MAX_BODY_CHARS)
    claims: List[str] = Field(default_factory=list)
    defenses: List[str] = Field(default_factory=list)
    risks: List[str] = Field(default_factory=list)
    strategy: str = Field(default="", max_length=MAX_BODY_CHARS)
    expected_resolution: str = Field(default="", max_length=MAX_BODY_CHARS)
    common_mistakes: List[str] = Field(default_factory=list)

    @field_validator(
        "legal_issues", "applicable_laws", "key_clauses", "evidence",
        "claims", "defenses", "risks", "common_mistakes",
    )
    @classmethod
    def bounded_lines(cls, value: List[str]) -> List[str]:
        if len(value) > MAX_LIST_ITEMS:
            raise ValueError(f"لا يمكن تجاوز {MAX_LIST_ITEMS} بنداً في القائمة الواحدة.")

        for line in value:
            if len(line) > MAX_LINE_CHARS:
                raise ValueError(f"لا يمكن تجاوز {MAX_LINE_CHARS} محرف في البند الواحد.")

        return value

    @model_validator(mode="after")
    def within_limits_and_unique_facts(self) -> "FullCaseDoc":
        if len(self.facts) > MAX_FACTS:
            raise ValueError(f"لا يمكن تجاوز {MAX_FACTS} واقعة في القضية.")

        if len(self.parties) > MAX_PARTIES:
            raise ValueError(f"لا يمكن تجاوز {MAX_PARTIES} طرفاً في القضية.")

        if len(self.timeline) > MAX_TIMELINE:
            raise ValueError(f"لا يمكن تجاوز {MAX_TIMELINE} حدثاً في التسلسل الزمني.")

        # معرّف مكرر يعني أن `revealed_facts` تشير إلى واقعتين، فتُكشف واحدة
        # ويظن المؤلف أنه كشف الأخرى.
        _reject_duplicates([fact.id for fact in self.facts], "معرّف واقعة مكرر")

        return self


class MissionEmailDoc(BaseModel):
    model_config = ConfigDict(populate_by_name=True)

    # المرسِل لا يكتبه المشرف: يُشتق من شخصية المهمة عند القراءة (FR-015).
    # يبقى الحقل موجوداً لأن القضية المدمجة تحمل نصّه الأصلي حرفياً، وتغييره
    # يغيّر بريداً يعمل منذ الإصدار الأول.
    from_: Optional[str] = Field(default=None, alias="from", max_length=200)
    subject: str = Field(default="", max_length=300)
    body: str = Field(default="", max_length=MAX_BODY_CHARS)
    attachments: List[str] = Field(default_factory=list)


class BranchDoc(BaseModel):
    reply_guidance: str = Field(default="", max_length=2000)
    next_action: str = Field(default="", max_length=2000)


class MissionDoc(BaseModel):
    """خطوة واحدة يعيشها المتدرب — وواجهة القضية الكاملة إليه.

    ثلاثة حقول تربطها بالقضية دون أن تنسخها:

    * `email.attachments` — أي المستندات تُسلَّم في هذه الخطوة.
    * `revealed_facts` — أي الوقائع (بمعرّفاتها في `full_case.facts`) صارت
      معلومة للمتدرب من هنا فصاعداً. هذه هي المعلومة التي يقيس بها المقيّم
      "هل كان بوسعه أن يعرف؟" قبل أن يخصم.
    * `expected_behaviors` / `critical_mistakes` — ما يُتوقَّع من متدرب كفء في
      *هذه* الخطوة، وما يُعدّ خطأً جسيماً فيها. مفصولان عن `evaluation` عمداً:
      `evaluation` معايير الدرجة، وهذان يصفان السلوك المتوقَّع في ضوء ما هو
      متاح — ودمجهما يُفقد المقيّم التمييز بين "معيار" و"سقف المتاح".
    """

    id: int = Field(..., ge=1)
    day: int = Field(default=1, ge=1)
    character: str = Field(default="", max_length=40)
    title: str = Field(default="", max_length=200)
    email: MissionEmailDoc = Field(default_factory=MissionEmailDoc)
    goal: str = Field(default="", max_length=2000)
    revealed_facts: List[str] = Field(default_factory=list)
    expected_behaviors: List[str] = Field(default_factory=list)
    critical_mistakes: List[str] = Field(default_factory=list)
    evaluation: List[str] = Field(default_factory=list)
    weights: Dict[str, float] = Field(default_factory=dict)
    branching: Dict[str, BranchDoc] = Field(default_factory=dict)

    @field_validator("weights")
    @classmethod
    def weights_are_whole_or_absent(cls, value: dict) -> dict:
        """الأوزان إما غائبة تماماً أو صحيحة تماماً — لا حالة بين بين.

        هذه قاعدة حفظ لا نشر: وزنٌ مجموعه 95% يعني درجةً محسوبة خطأً، وهو خطأ
        صامت لا يظهر إلا في درجة متدرب. أما غيابها كلياً فمسودة غير مكتملة.
        """
        if not value:
            return value

        unknown = set(value) - set(COMPETENCY_KEYS)
        if unknown:
            raise ValueError(
                f"كفاءات غير معروفة: {', '.join(sorted(unknown))}."
            )

        missing = set(COMPETENCY_KEYS) - set(value)
        if missing:
            raise ValueError(
                "يجب تحديد وزن لكل الكفاءات الأربع أو تركها فارغة تماماً."
            )

        total = sum(value.values())
        if abs(total - 1.0) > WEIGHT_TOLERANCE:
            raise ValueError(
                f"مجموع الأوزان يجب أن يساوي 100% (الحالي {total:.0%})."
            )

        return value

    @field_validator("branching")
    @classmethod
    def known_statuses_only(cls, value: dict) -> dict:
        unknown = set(value) - {"excellent", "average", "poor"}
        if unknown:
            raise ValueError(
                f"حالات تفريع غير معروفة: {', '.join(sorted(unknown))}."
            )

        return value


class SimulationDoc(BaseModel):
    id: str = Field(..., min_length=1, max_length=60)
    name: str = Field(..., min_length=1, max_length=200)
    description: str = Field(default="", max_length=2000)
    state: str = Field(default="draft")
    builtin: bool = False
    revision: int = Field(default=1, ge=1)
    created_at: Optional[str] = None
    updated_at: Optional[str] = None
    updated_by: Optional[str] = None
    # القضية الكاملة أولاً في الترتيب لأنها مصدر الحقيقة الذي يشير إليه ما بعدها.
    full_case: FullCaseDoc = Field(default_factory=FullCaseDoc)
    characters: List[CharacterDoc] = Field(default_factory=list)
    documents: List[DocumentDoc] = Field(default_factory=list)
    missions: List[MissionDoc] = Field(default_factory=list)

    @field_validator("state")
    @classmethod
    def known_state(cls, value: str) -> str:
        if value not in STATES:
            raise ValueError(f"حالة غير معروفة: {value}.")

        return value

    @model_validator(mode="after")
    def within_limits_and_unique(self) -> "SimulationDoc":
        if len(self.missions) > MAX_MISSIONS:
            raise ValueError(f"لا يمكن تجاوز {MAX_MISSIONS} مهمة في المحاكاة.")

        if len(self.documents) > MAX_DOCUMENTS:
            raise ValueError(f"لا يمكن تجاوز {MAX_DOCUMENTS} مستنداً في المحاكاة.")

        _reject_duplicates(
            [doc.id for doc in self.documents], "معرّف مستند مكرر"
        )
        _reject_duplicates(
            [char.key for char in self.characters], "معرّف شخصية مكرر"
        )
        # صندوق واحد لشخصيتين يعني اسمين يصلان المتدرب من عنوان واحد — وهو
        # بالضبط العطل الذي أُنشئت من أجله صناديق الشخصيات المنفصلة (FR-015b).
        _reject_duplicates(
            [char.mailbox for char in self.characters], "صندوق بريد مستخدم بالفعل"
        )

        return self


def _reject_duplicates(values: list, message: str) -> None:
    seen = set()

    for value in values:
        if value in seen:
            raise ValueError(f"{message}: {value}.")

        seen.add(value)


def mission_gaps(mission: MissionDoc, simulation: SimulationDoc) -> List[dict]:
    """ما ينقص هذه المهمة كي تصلح للنشر. قائمة كاملة لا أول عطل.

    المشرف الذي يُخبَر بعطل واحد في كل محاولة يكتشف الرابع بعد أربع محاولات.
    """
    gaps = []

    def gap(field: str, message: str) -> None:
        gaps.append({"mission_id": mission.id, "field": field, "message": message})

    if not mission.title.strip():
        gap("title", "عنوان المهمة مطلوب.")

    if not mission.email.subject.strip():
        gap("email.subject", "موضوع البريد مطلوب.")

    if not mission.email.body.strip():
        gap("email.body", "نص البريد مطلوب.")

    if not mission.goal.strip():
        gap("goal", "هدف المهمة مطلوب.")

    if not [item for item in mission.evaluation if item.strip()]:
        gap("evaluation", "معايير التقييم مطلوبة.")

    if not mission.weights:
        gap("weights", "أوزان الكفاءات مطلوبة.")

    if not mission.character.strip():
        gap("character", "شخصية المرسِل مطلوبة.")
    elif mission.character not in {char.key for char in simulation.characters}:
        gap("character", f"الشخصية {mission.character} غير موجودة في هذه المحاكاة.")

    for status in ("excellent", "average", "poor"):
        branch = mission.branching.get(status)

        if branch is None or not branch.reply_guidance.strip():
            gap(f"branching.{status}", f"أسلوب الرد لحالة {status} مطلوب.")

        if branch is None or not branch.next_action.strip():
            gap(f"branching.{status}.next_action", f"الخطوة التالية لحالة {status} مطلوبة.")

    known_documents = {doc.id for doc in simulation.documents}

    for doc_id in mission.email.attachments:
        if doc_id not in known_documents:
            gap("email.attachments", f"المستند {doc_id} غير موجود في هذه المحاكاة.")

    facts = {fact.id: fact for fact in simulation.full_case.facts}

    for fact_id in mission.revealed_facts:
        fact = facts.get(fact_id)

        if fact is None:
            gap("revealed_facts", f"الواقعة {fact_id} غير موجودة في القضية الكاملة.")
        elif fact.hidden:
            # وإلا لكان الحقل وعداً لا يُوفى: واقعة موسومة "لا تُكشف" تكشفها
            # مهمة، فيقرأ المقيّم أنها متاحة للمتدرب ويخصم على عدم ذكرها.
            gap(
                "revealed_facts",
                f"الواقعة {fact_id} موسومة كواقعة خفيّة، ولا يجوز كشفها في مهمة.",
            )

    return gaps


def full_case_gaps(simulation: SimulationDoc) -> List[dict]:
    """ما يمنع نشر المحاكاة من جهة القضية الكاملة.

    المطلوب حدٌّ أدنى واحد: `summary`. محاكاةٌ منشورة بلا قضية كاملة تعني
    مقيّماً لا يعرف حقيقة القضية — أي بالضبط السلوك الذي وُجدت هذه الطبقة
    لإنهائه. أما بقية الحقول (التحليل، الدفوع، الاستراتيجية) فتُترك اختياريةً
    عمداً: اشتراطها جميعاً يحوّل التأليف إلى استمارة من عشرين حقلاً إلزامياً،
    والمشرف الذي يُجبَر على ملء حقل لا يملك محتواه يملؤه بنص لا معنى له.
    """
    if simulation.full_case.summary.strip():
        return []

    return [{
        "mission_id": None,
        "field": "full_case.summary",
        "message": "ملخص القضية الكاملة مطلوب قبل النشر — هو ما يعرفه المقيّم عن حقيقة القضية.",
    }]


def publish_gaps(simulation: SimulationDoc) -> List[dict]:
    """كل ما يمنع نشر هذه المحاكاة، من جانب الـ Agent وحده.

    بوابة الصناديق المُهيَّأة يفحصها Laravel ويدمج نتيجتها مع هذه — لا أحد من
    الطرفين يملك نصف المعرفة الآخر (config/mailboxes.php مقابل data/).
    """
    gaps = full_case_gaps(simulation)

    if not simulation.missions:
        gaps.append({
            "mission_id": None,
            "field": "missions",
            "message": "المحاكاة لا تحتوي أي مهمة.",
        })

    for mission in simulation.missions:
        gaps.extend(mission_gaps(mission, simulation))

    days = sorted({mission.day for mission in simulation.missions})

    # أيام متقطعة (1 ثم 3) تعني يوماً لا يصل المتدرب فيه شيء، وعرضاً في اللوحة
    # عن يوم فارغ. الترقيم المتصل شرط نشر لا تفصيلة عرض (FR-012b).
    if days and days != list(range(1, len(days) + 1)):
        gaps.append({
            "mission_id": None,
            "field": "day",
            "message": "أيام المحاكاة يجب أن تكون متسلسلة بدءاً من اليوم 1.",
        })

    return gaps
