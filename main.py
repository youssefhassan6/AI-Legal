import logging
from pathlib import Path

from fastapi import FastAPI
from fastapi.staticfiles import StaticFiles

from app.config import settings
from app.routes.admin_simulations import router as admin_simulations_router
from app.routes.simulation import router as simulation_router
from app.services.agent_auth import warn_if_unprotected
from app.services.overrides_migration import run as migrate_legacy_overrides

logging.basicConfig(level=logging.INFO)

STATIC_DIR = Path(__file__).parent / "static"

app = FastAPI(title=settings.APP_NAME)

# Say plainly, in the service journal, whether access control is on.
warn_if_unprotected()

# ترحيل تعديلات الرسائل القديمة قبل خدمة أي طلب: deploy.sh يعيد تشغيل الـ Agent
# قبل ترحيل Laravel، فحين يسأل أمر artisan عن المحاكاة المُرحَّلة تكون موجودة.
migrate_legacy_overrides()

app.include_router(simulation_router)
app.include_router(admin_simulations_router)

app.mount("/static", StaticFiles(directory=STATIC_DIR), name="static")


@app.get("/health")
def health():
    return {
        "status": "ok"
    }
