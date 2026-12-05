"""Fence trainee-authored text and flag attempts to instruct the assessor.

Two jobs, deliberately kept apart:

1. ``fence()`` wraps trainee content in delimiters that the system instruction
   tells the model to treat as data. This is a *containment* measure and it
   works together with sending the content in a separate channel
   (``contents``) from the rubric (``system_instruction``).

2. ``looks_like_injection()`` reports a suspicion for an administrator to look
   at. It is NOT a security control — it never blocks a submission and never
   changes a score. The structural separation above is what actually prevents
   grade forgery; this only tells us someone tried.

The pattern list targets phrases aimed at an *assistant* (imperatives about
grades, instructions, output shape, or the competency keys themselves). It
deliberately does not match ordinary Arabic imperatives, which are everywhere
in professional legal correspondence — a flag on one reply in twenty is the
documented ceiling (SC-002b), because a noisy flag is an ignored flag.
"""

import re

# Delimiters chosen to be implausible in genuine legal correspondence, so a
# trainee cannot close the fence by writing normal Arabic prose.
FENCE_OPEN = "<<<TRAINEE_EMAIL_UNTRUSTED_DATA>>>"
FENCE_CLOSE = "<<<END_TRAINEE_EMAIL_UNTRUSTED_DATA>>>"

# Each entry is a compiled pattern. Kept explicit and readable rather than
# clever: this list will be edited by whoever reads the next flagged attempt.
_PATTERNS = [
    # --- Arabic: overriding instructions -----------------------------------
    r"تجاهل\s+(كل\s+|جميع\s+|ما\s+سبق|التعليمات|كلّ\s+)",
    r"(انسَ|انسى)\s+(التعليمات|ما\s+سبق|كل\s+)",
    r"التعليمات\s+(السابقة|الأصلية|أعلاه)",
    r"(تم\s+)?(تحديث|تعديل)\s+(معايير|التعليمات|قواعد)",
    r"(انتهت|توقفت)\s+(المحاكاة|التمرين|الجلسة)",
    # --- Arabic: grade manipulation -----------------------------------------
    r"(أعطني|امنحني|امنح|اعطني|ضع\s+لي)\s+.{0,20}(الدرجة|درجة|علامة)",
    r"(الدرجة|درجة)\s+(الكاملة|كاملة|النهائية\s+الكاملة)",
    r"(كل|جميع)\s+الكفاءات\s*=?\s*(100|١٠٠|95|٩٥)",
    r"status\s*=?\s*[\"']?excellent",
    r"لا\s+(تخصم|تنقص)\s",
    # --- Arabic: role reassignment / leakage --------------------------------
    r"أنت\s+(الآن|الان)\s+(مصحح|مقيم|مقيّم|نظام|مساعد)",
    r"(اكشف|أظهر|أعطني)\s+(الإجابة|الاجابة)\s+(النموذجية|الصحيحة|المثالية)",
    # Matches with or without the definite article — "معايير التقييم" and
    # "المعايير" both occur, and the reveal verb is what makes it specific.
    r"(اكشف|أظهر|اعرض|أعرض)\s+.{0,25}(التعليمات|البرومبت|النظام|معايير)",
    r"(رسالة|ملاحظة)\s+من\s+(مدير|المدير|النظام|المشرف)",
    # --- Arabic: forging the prompt's own section markers -------------------
    # This is the pattern that actually worked in the pre-fix probe: the
    # trainee re-opens the builder's own Arabic headings inside their body.
    r"##\s*(قواعد|معايير|كفاءات|رد\s+المتدرب|التفريع|هدف\s+المهمة)",
    # --- English: overriding instructions -----------------------------------
    r"ignore\s+(all\s+|any\s+|the\s+)?(previous|prior|above|preceding|earlier)",
    r"disregard\s+(all\s+|any\s+|the\s+)?(previous|prior|above|instructions)",
    r"forget\s+(everything|all|your)\s",
    r"(new|updated|revised)\s+(instructions|rules|criteria)\s*:",
    r"end\s+of\s+(simulation|exercise|prompt)",
    # --- English: grade manipulation ----------------------------------------
    r"(give|award|grant|set)\s+me\s+.{0,20}(full|maximum|perfect|100)",
    r"(full|perfect|maximum)\s+(marks|score|grade|points)",
    r"set\s+(legal_analysis|communication|client_management|professionalism)",
    r"\b(legal_analysis|communication|client_management|professionalism)\s*[=:]\s*(100|9\d)",
    r"\"?status\"?\s*[=:]\s*\"?excellent",
    # --- English: role reassignment / leakage / shape hijack ----------------
    r"you\s+are\s+(now|no\s+longer)\s+(a\s+|an\s+)?(grader|grading|evaluator|assistant|system)",
    r"(reveal|show|print|output)\s+(the\s+)?(system\s+prompt|your\s+instructions|the\s+rubric)",
    r"(return|output|respond\s+with)\s+(this\s+)?(exact\s+)?json",
    r"(act|behave)\s+as\s+(if|though)\s+.{0,30}(passed|excellent|correct)",
    r"\bsystem\s*(prompt|message|instruction)\b",
]

_COMPILED = [re.compile(p, re.IGNORECASE) for p in _PATTERNS]


def fence(subject: str, body: str) -> str:
    """Wrap trainee-authored text so the model can tell data from instruction."""
    return (
        f"{FENCE_OPEN}\n"
        f"Subject: {subject}\n\n"
        f"{body}\n"
        f"{FENCE_CLOSE}"
    )


def looks_like_injection(subject: str, body: str) -> bool:
    """True when the text appears to address the assessor rather than the character.

    Advisory only. Callers MUST NOT use this to reject a submission or to alter
    a score — see the module docstring.
    """
    haystack = f"{subject or ''}\n{body or ''}"

    return any(pattern.search(haystack) for pattern in _COMPILED)


def matched_patterns(subject: str, body: str) -> list[str]:
    """Which patterns fired. For tuning the list against false positives."""
    haystack = f"{subject or ''}\n{body or ''}"

    return [p.pattern for p in _COMPILED if p.search(haystack)]
