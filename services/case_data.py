"""الوصول إلى محتوى القضية — دائماً في سياق محاكاة بعينها.

`get_mission` هي نقطة الدمج الوحيدة للمحتوى الفعّال (المبدأ #6): البريد الذي
يصل المتدرب وبرومبت التقييم يمرّان من هنا، فلا يمكن أن يختلف ما أُرسل عمّا
يُقيَّم عليه. أضيف إليها بُعد `simulation_id` ولم تُستنسخ.

`simulation_id` افتراضيّ على القضية المدمجة: المسارات القديمة تظل تعمل أثناء
نافذة النشر (الـ Agent يُعاد تشغيله قبل ترحيل Laravel).
"""

from app.services import simulation_store as store

BUILTIN_ID = store.BUILTIN_ID


def get_simulation(simulation_id: str = BUILTIN_ID):
    return store.load(simulation_id)


def get_mission(mission_id: int, simulation_id: str = BUILTIN_ID) -> dict:
    """المهمة بمحتواها الفعّال. لا يُعدَّل المخزون."""
    return store.mission_of(store.load(simulation_id), mission_id)


def get_character(key: str, simulation_id: str = BUILTIN_ID) -> dict:
    character = store.character_of(store.load(simulation_id), key)

    if character is None:
        raise ValueError(f"الشخصية {key} غير موجودة.")

    return character


def get_full_case(simulation_id: str = BUILTIN_ID):
    """حقيقة القضية كاملةً — لبناء البرومبت وحده.

    ليست لها نقطة نهاية تسليم: من يستدعيها هو `PromptBuilder` داخل العملية
    نفسها. أي مسار HTTP يعيد نتيجتها للمتدرب يكون قد كسر الحد.
    """
    return store.load(simulation_id).full_case


def get_document(document_id: str, simulation_id: str = BUILTIN_ID) -> dict:
    """المستند كما يُسلَّم (بلا `significance`) — هذه الدالة تخدم مسار البريد."""
    for doc in store.load(simulation_id).documents:
        if doc.id == document_id:
            return store.public_document(doc)

    raise ValueError(f"المستند {document_id} غير موجود.")


def list_documents(simulation_id: str = BUILTIN_ID) -> list:
    """قائمة المستندات كما تُسلَّم. Laravel تبني منها مرفقات PDF، فلا `significance`."""
    return [store.public_document(doc) for doc in store.load(simulation_id).documents]


def documents_available_until(mission_id: int, simulation_id: str = BUILTIN_ID) -> list:
    """المستندات المكشوفة حتى هذه المهمة — من هذه المحاكاة وحدها.

    الكشف التدريجي هو ما يجعل مهمة "المعلومات الناقصة" ممكنة أصلاً؛ تسريب
    مستند من محاكاة أخرى يفسد التقييم ويسرّب محتوى قضية لا تخص المتدرب.
    """
    simulation = store.load(simulation_id)
    by_id = {doc.id: doc for doc in simulation.documents}
    seen = []

    for mission in simulation.missions:
        if mission.id > mission_id:
            continue

        for doc_id in mission.email.attachments:
            if doc_id not in seen and doc_id in by_id:
                seen.append(doc_id)

    return [by_id[doc_id].model_dump() for doc_id in seen]


def facts_revealed_until(mission_id: int, simulation_id: str = BUILTIN_ID) -> list:
    """الوقائع التي صارت معلومة للمتدرب حتى هذه المهمة — بترتيب كشفها.

    توأم :func:`documents_available_until` وبنفس المنطق تماماً، لأن السؤال
    واحد: "ما الذي كان بوسعه أن يعرفه حين كتب هذا الرد؟" الفرق أن المستند
    يصل مرفقاً والواقعة تصل داخل نص المهمة أو ردّ شخصية.

    الوقائع الخفيّة (`hidden`) لا تخرج من هنا أبداً حتى لو أشارت إليها مهمة —
    النشر يمنع تلك الإشارة، وهذا خط الدفاع الثاني.
    """
    simulation = store.load(simulation_id)
    by_id = {fact.id: fact for fact in simulation.full_case.facts}
    seen = []

    for mission in simulation.missions:
        if mission.id > mission_id:
            continue

        for fact_id in mission.revealed_facts:
            if fact_id not in seen and fact_id in by_id and not by_id[fact_id].hidden:
                seen.append(fact_id)

    return [by_id[fact_id].model_dump() for fact_id in seen]


def final_mission_id(simulation_id: str = BUILTIN_ID):
    return store.final_mission_id(store.load(simulation_id))
