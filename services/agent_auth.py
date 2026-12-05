"""Shared-secret check between the Laravel dashboard and this service.

Enforcement is conditional on the secret being configured:

- ``AGENT_API_KEY`` empty  → serve everyone, warn once at startup.
- ``AGENT_API_KEY`` set    → require a matching ``X-Agent-Key`` header.

That asymmetry is deliberate. The dashboard and this service are separate
systemd units restarted at different moments by deploy.sh, so a hard requirement
would create a window where one side has the secret and the other does not, and
trainee assessment would fail during it. Tying enforcement to the secret's
presence means an environment becomes protected the moment it is configured,
with no second deployment and no outage — and a fresh developer checkout with no
.env keeps working.

The trade-off: an operator who never sets the key is no better off than before.
Hence the startup warning, and the recorded follow-up to make enforcement
unconditional in a later release.
"""

import hmac
import logging

from fastapi import Header, HTTPException

from app.config import settings

logger = logging.getLogger(__name__)

_ENFORCEMENT_ACTIVE = bool(settings.AGENT_API_KEY)


def warn_if_unprotected() -> None:
    """Log the state of access control once, at startup."""
    if _ENFORCEMENT_ACTIVE:
        logger.info(
            "Agent access control ACTIVE — X-Agent-Key required on all "
            "endpoints except /health."
        )
        return

    logger.warning(
        "Agent access control INACTIVE: AGENT_API_KEY is not set, so every "
        "caller that can reach this port is served. This is safe only while the "
        "service is bound to 127.0.0.1. Set AGENT_API_KEY here and in "
        "laravel/.env to enable it. See docs/SECURITY-RUNBOOK.md."
    )


def require_agent_key(x_agent_key: str | None = Header(default=None)) -> None:
    """FastAPI dependency guarding the substantive routers.

    Attached per-router rather than as HTTP middleware so that /health and the
    /static mount stay reachable by construction, instead of depending on a
    path-prefix allowlist that has to be kept in step with the routes.
    """
    if not _ENFORCEMENT_ACTIVE:
        return

    if x_agent_key is None:
        raise HTTPException(status_code=401, detail="Missing agent key.")

    # Constant-time: a timing oracle on the comparison would leak the secret one
    # byte at a time to anyone who can reach the port.
    if not hmac.compare_digest(x_agent_key, settings.AGENT_API_KEY):
        raise HTTPException(status_code=401, detail="Invalid agent key.")
