#!/usr/bin/env python3
"""Fails when a credential appears in a tracked file.

The repository already learned this lesson the expensive way: `admin12345` was
committed and is still in the history, which is why docs/SECURITY-RUNBOOK.md §2
exists. Nothing in CI would have noticed then, and nothing would notice a
Gemini key pasted into config.py tomorrow. This is that missing check.

Scope is deliberately the tracked working tree, not history. History is
immutable and already documented; what this prevents is the *next* commit.

Two ways to silence a hit, both leaving a trace:
  - append `secret-scan:allow` as a comment on the offending line
  - add a regex to scripts/secret-scan-allow.txt, matched against "path:text"

Stdlib only — same reason as check_env.py.
"""

import os
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
ALLOWFILE = ROOT / "scripts" / "secret-scan-allow.txt"

# Provider-shaped credentials. These are worth failing on unconditionally:
# nothing that matches one of them is ever a legitimate literal in source.
PATTERNS = [
    ("google api key", re.compile(r"AIza[0-9A-Za-z_\-]{35}")),
    ("openai key", re.compile(r"\bsk-[A-Za-z0-9]{32,}\b")),
    ("aws access key id", re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b")),
    ("github token", re.compile(r"\bgh[pousr]_[A-Za-z0-9]{36}\b")),
    ("slack token", re.compile(r"\bxox[baprs]-[0-9A-Za-z-]{10,}")),
    ("private key", re.compile(r"-----BEGIN (?:[A-Z]+ )*PRIVATE KEY-----")),
    # A quoted literal assigned to a credential-shaped name. Broader and so
    # noisier than the above; the validation-rule exemption below is what keeps
    # it usable in a Laravel codebase.
    (
        "hard-coded credential",
        re.compile(
            r"\b(?:password|passwd|secret|api[_-]?key|access[_-]?token|auth[_-]?token)\b"
            r"[\"']?\s*(?:=>|[=:])\s*[\"']([^\"'\s]{8,})[\"']",
            re.IGNORECASE,
        ),
    ),
]

# `'password' => 'required|string'` is a validation rule, not a credential.
# Recognising the shape beats listing every controller in the allowlist.
VALIDATION_RULE = re.compile(r"^[a-z_]+(?:[:|][a-z_0-9,\-]+)+$")
TEST_PATH = re.compile(r"(^|/)(tests|database/factories|database/seeders)/")
# Validation rules, plus the Eloquent cast names that share the shape:
# `'password' => 'hashed'` and `'password' => 'encrypted'` are declarations
# *about* a credential column, never a credential. `encrypted:array` and the
# like already pass as VALIDATION_RULE — only the bare word needs listing.
RULE_WORDS = {
    "required", "string", "email", "nullable", "confirmed", "hashed",
    "boolean", "current_password", "sometimes", "filled", "encrypted",
}

SKIP_PREFIXES = (
    "laravel/vendor/", "laravel/node_modules/", "laravel/public/build/",
    "venv/", "static/fonts/", "static/images/",
)
SKIP_SUFFIXES = (
    ".lock", ".min.js", ".min.css", ".map", ".png", ".jpg", ".jpeg", ".gif",
    ".ico", ".pdf", ".woff", ".woff2", ".ttf", ".otf", ".svg",
)

RED, GRN, DIM, OFF = "\033[31m", "\033[32m", "\033[2m", "\033[0m"
if not sys.stdout.isatty() or os.environ.get("NO_COLOR"):
    RED = GRN = DIM = OFF = ""


def load_allowlist() -> list:
    if not ALLOWFILE.exists():
        return []
    out = []
    for line in ALLOWFILE.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if line and not line.startswith("#"):
            out.append(re.compile(line))
    return out


def tracked_files() -> list:
    out = subprocess.run(
        ["git", "ls-files", "-z"], cwd=ROOT, capture_output=True, text=True, check=True
    ).stdout
    return [
        p for p in out.split("\0")
        if p and not p.startswith(SKIP_PREFIXES) and not p.endswith(SKIP_SUFFIXES)
    ]


def exempt(label: str, path: str, match: re.Match) -> bool:
    """True when a 'hard-coded credential' hit is structurally not one.

    The provider-shaped patterns are never exempted anywhere: a real Gemini key
    pasted into a test file is still a real Gemini key. Only the broad
    quoted-literal rule is relaxed, and only where a literal password is the
    point — a factory's `'password' => 'password'`  secret-scan:allow
    — or a validation rule that happens to sit on the right of the same arrow.

    (The marker is not decoration: this scanner scans itself, and the example
    on that line is a genuine match. Leaving it to fire would have been the
    first thing anyone silenced with a directory-wide exclusion.)
    """
    if label != "hard-coded credential":
        return False
    if TEST_PATH.search(path):
        return True
    value = match.group(1)
    return value in RULE_WORDS or bool(VALIDATION_RULE.match(value))


def main() -> int:
    allowlist = load_allowlist()
    hits = []

    for rel in tracked_files():
        path = ROOT / rel
        try:
            text = path.read_text(encoding="utf-8")
        except (UnicodeDecodeError, FileNotFoundError):
            continue  # binary, or tracked-but-deleted in the working tree

        for lineno, line in enumerate(text.splitlines(), 1):
            if "secret-scan:allow" in line:
                continue
            for label, pattern in PATTERNS:
                m = pattern.search(line)
                if not m or exempt(label, rel, m):
                    continue
                subject = f"{rel}:{m.group(0)}"
                if any(a.search(subject) for a in allowlist):
                    continue
                hits.append((rel, lineno, label))

    for rel, lineno, label in hits:
        # The matched text is never printed: it is the secret.
        print(f"{RED}  fail {OFF} {rel}:{lineno}: {label}")

    if hits:
        print(
            f"{DIM}         rotate it first, then remove it from the file. "
            f"A false positive goes in scripts/secret-scan-allow.txt or gets "
            f"`secret-scan:allow` on the line.{OFF}"
        )
    else:
        print(f"{GRN}  ok   {OFF} {len(tracked_files())} tracked files, no credentials found")
    return 1 if hits else 0


if __name__ == "__main__":
    sys.exit(main())
