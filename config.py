from dotenv import load_dotenv
import os

load_dotenv()


class Settings:
    APP_NAME = os.getenv("APP_NAME", "AI Legal Simulation")
    GEMINI_API_KEY = os.getenv("GEMINI_API_KEY")
    GEMINI_MODEL = os.getenv("GEMINI_MODEL", "gemini-3.1-flash-lite")

    # Shared secret with Laravel. Empty means access control is INACTIVE: the
    # service warns at startup and keeps serving, so the deployment that
    # introduces the key cannot take assessment offline while the two
    # independently-restarted processes disagree about it.
    AGENT_API_KEY = os.getenv("AGENT_API_KEY", "")

    # Spend cap on /simulate — the only endpoint that costs money per call.
    SIMULATE_RATE_LIMIT = int(os.getenv("SIMULATE_RATE_LIMIT", "30"))
    SIMULATE_RATE_WINDOW = int(os.getenv("SIMULATE_RATE_WINDOW", "60"))


settings = Settings()
