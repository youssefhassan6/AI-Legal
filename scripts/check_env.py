#!/usr/bin/env python3
"""Holds both .env files to the contract in scripts/env-schema.txt.

Two different failures are worth catching, and they need different modes:

  --schema-only   Does .env.example document everything the code reads? This is
                  the check CI can run, because CI has no real secrets: it does
                  `cp .env.example .env` and every credential is blank.

  (default)       Everything above, plus: does the .env on *this* machine
                  actually have the required values, and is it readable only by
                  its owner? Only meaningful where a real .env exists.

No value is ever printed. Keys marked `secret` are reported by name and verdict
only, so this is safe to run with output going anywhere.

Stdlib only, on purpose — it has to run before anyone has installed anything.
"""

import os
import re
import stat
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SCHEMA = ROOT / "scripts" / "env-schema.txt"

# scope -> (runtime file, template file)
SCOPES = {
    "agent": (ROOT / ".env", ROOT / ".env.example"),
    "laravel": (ROOT / "laravel" / ".env", ROOT / "laravel" / ".env.example"),
}

# Values that parse as "filled in" but mean nobody filled them in. Matched
# case-insensitively against the whole value, after quote stripping.
PLACEHOLDERS = re.compile(
    r"^(changeme|change-me|todo|tbd|xxx+|your[-_ ]?\w*|<.*>|secret|password|"
    r"app-password.*|例|placeholder)$",
    re.IGNORECASE,
)

RED, YEL, GRN, DIM, OFF = "\033[31m", "\033[33m", "\033[32m", "\033[2m", "\033[0m"
if not sys.stdout.isatty() or os.environ.get("NO_COLOR"):
    RED = YEL = GRN = DIM = OFF = ""


def parse_env(path: Path) -> dict:
    """KEY=value pairs from a dotenv file. Quotes stripped, `export` tolerated."""
    out = {}
    if not path.exists():
        return out
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, _, value = line.removeprefix("export ").partition("=")
        out[key.strip()] = value.strip().strip("\"'")
    return out


def parse_schema() -> list:
    rows = []
    for lineno, line in enumerate(SCHEMA.read_text(encoding="utf-8").splitlines(), 1):
        line = line.split("#", 1)[0].strip()
        if not line:
            continue
        parts = line.split()
        if len(parts) != 4:
            sys.exit(f"{SCHEMA.name}:{lineno}: expected 4 columns, got {len(parts)}")
        scope, key, requirement, kind = parts
        if scope not in SCOPES:
            sys.exit(f"{SCHEMA.name}:{lineno}: unknown scope {scope!r}")
        if requirement not in ("required", "optional") or kind not in ("secret", "plain"):
            sys.exit(f"{SCHEMA.name}:{lineno}: bad requirement/kind")
        rows.append((scope, key, requirement, kind))
    return rows


def main() -> int:
    schema_only = "--schema-only" in sys.argv
    rows = parse_schema()
    errors, warnings = [], []

    for scope, (runtime_path, template_path) in SCOPES.items():
        declared = [r for r in rows if r[0] == scope]
        rel_runtime = runtime_path.relative_to(ROOT)
        rel_template = template_path.relative_to(ROOT)

        if not template_path.exists():
            errors.append(f"{rel_template} is missing — the template is the documentation")
            continue

        template = parse_env(template_path)

        # 1. The template documents every key the code reads.
        for _, key, requirement, _ in declared:
            if key not in template:
                errors.append(
                    f"{rel_template}: {key} is read by the code but not documented "
                    f"({requirement}) — add it, empty if secret"
                )

        if schema_only:
            continue

        # 2. This machine's .env satisfies the contract.
        if not runtime_path.exists():
            note = f"{rel_runtime} does not exist"
            # The agent runs fine on defaults minus the Gemini key, so an absent
            # root .env is a real problem; but say so once, not once per key.
            errors.append(f"{note} — copy {rel_template} to it and fill it in")
            continue

        mode = stat.S_IMODE(runtime_path.stat().st_mode)
        if mode & 0o077:
            errors.append(
                f"{rel_runtime} is mode {mode:04o}, readable beyond its owner — "
                f"fix with: chmod 600 {rel_runtime}"
            )

        runtime = parse_env(runtime_path)

        for _, key, requirement, kind in declared:
            value = runtime.get(key, "")
            if key not in runtime:
                (errors if requirement == "required" else warnings).append(
                    f"{rel_runtime}: {key} is absent"
                )
                continue
            if value == "":
                if requirement == "required":
                    errors.append(f"{rel_runtime}: {key} is empty")
                continue
            if kind == "secret":
                if PLACEHOLDERS.match(value):
                    errors.append(f"{rel_runtime}: {key} still holds a placeholder")
                elif template.get(key, "") not in ("", "null") and value == template[key]:
                    errors.append(
                        f"{rel_runtime}: {key} is still the value from {rel_template}"
                    )

        # 3. Drift the other way: something an operator added by hand and nobody
        # wrote down. Not fatal — the next person just won't know it exists.
        declared_keys = {r[1] for r in declared}
        for key in runtime:
            if key not in template and key in declared_keys:
                warnings.append(f"{rel_runtime}: {key} set here but absent from {rel_template}")

    for w in warnings:
        print(f"{YEL}  warn {OFF} {w}")
    for e in errors:
        print(f"{RED}  fail {OFF} {e}")

    if not errors:
        scope_note = "schema" if schema_only else "schema + this machine's .env"
        print(f"{GRN}  ok   {OFF} {len(rows)} keys checked ({scope_note})")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
