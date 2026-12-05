"""ترحيل تعديلات رسائل المهام القديمة إلى محاكاة مؤلَّفة — مرة واحدة، عند الإقلاع.

الطبقة القديمة (`data/mission_email_overrides.json`) كانت تسمح للمشرف بإعادة
كتابة مُرسِل رسالة المهمة وموضوعها ونصّها فوق القضية المدمجة. صارت القضية
المدمجة للقراءة فقط، فلو حُذفت الطبقة وحدها لعاد كل متدرب في منتصف تدريبه يتلقى
النصّ الأصلي بدل النص الذي كان يتلقاه — تغييرٌ صامت في محتوى تدريب جارٍ.

الحل: تُصبّ التعديلات في محاكاة مستقلة `builtin-customized`، ويُنقل إليها كل
متدرب قائم (خطوة يؤديها أمر artisan في Laravel، فهو من يملك جدول المتدربين).
القضية المدمجة تعود إلى نصّها المشحون.

العملية idempotent: ملف التعديلات يُعاد تسميته `.migrated` بعد النجاح، ووجود
المحاكاة الهدف يكفي لتخطي العمل. الإقلاع المتكرر لا يكرّر شيئاً.
"""

import json
import logging
from pathlib import Path

log = logging.getLogger(__name__)

BASE = Path(__file__).parent.parent / "data"
LEGACY_PATH = BASE / "mission_email_overrides.json"

MIGRATED_ID = "builtin-customized"
MIGRATED_NAME = "نزاع عقد توريد (نسخة معدّلة)"

FIELDS = ("from", "subject", "body")


def _load_legacy() -> dict:
    if not LEGACY_PATH.exists():
        return {}

    try:
        with open(LEGACY_PATH, encoding="utf-8") as f:
            data = json.load(f)
    except (json.JSONDecodeError, OSError):
        # ملف تالف لا يبرّر إيقاف الخدمة؛ يُترك مكانه ليُفحص يدوياً.
        log.warning("legacy overrides file is unreadable — leaving it in place")
        return {}

    return data if isinstance(data, dict) else {}


def run() -> str | None:
    """يُنفَّذ عند الإقلاع. يعيد معرّف المحاكاة المُنشأة، أو None إن لا شيء لترحيله."""
    from app.services import simulation_store as store

    overrides = _load_legacy()

    if not overrides:
        return None

    if store.exists(MIGRATED_ID):
        _retire_legacy_file()
        return MIGRATED_ID

    builtin = store.load(store.BUILTIN_ID)
    migrated = builtin.model_copy(deep=True)
    migrated.id = MIGRATED_ID
    migrated.name = MIGRATED_NAME
    migrated.description = "أُنشئت تلقائياً من تعديلات رسائل المهام السابقة."
    migrated.builtin = False
    migrated.state = "published"
    migrated.revision = 1

    applied = 0

    for mission in migrated.missions:
        override = overrides.get(str(mission.id)) or {}

        for field in FIELDS:
            value = override.get(field)

            if value in (None, ""):
                continue

            if field == "from":
                mission.email.from_ = value
            else:
                setattr(mission.email, field, value)

            applied += 1

    store.save(migrated, updated_by="migration")
    _retire_legacy_file()

    log.info(
        "migrated %s override field(s) into simulation %s", applied, MIGRATED_ID
    )

    return MIGRATED_ID


def _retire_legacy_file() -> None:
    if LEGACY_PATH.exists():
        LEGACY_PATH.rename(LEGACY_PATH.with_suffix(".json.migrated"))
