from google import genai
from google.genai import types
import json
import re

from app.config import settings
from app.model.schemas import AIResponse


def _extract_json(text: str) -> dict:
    text = text.strip()
    text = re.sub(r"^```(?:json)?\s*", "", text)
    text = re.sub(r"\s*```$", "", text)

    start = text.find("{")

    if start == -1:
        raise json.JSONDecodeError("No JSON object found", text, 0)

    data, _ = json.JSONDecoder().raw_decode(text, start)

    return data


class GeminiService:

    def __init__(self):
        self._client = None

    @property
    def client(self):
        if self._client is None:
            if not settings.GEMINI_API_KEY:
                raise RuntimeError("GEMINI_API_KEY is not configured.")

            self._client = genai.Client(
                api_key=settings.GEMINI_API_KEY
            )

        return self._client

    def generate_json(self, prompt) -> AIResponse:
        """Run one assessment turn.

        ``prompt`` is a ``PromptBuilder.Prompt`` — the rubric and the trainee's
        email in two separate channels. They are NOT concatenated: keeping the
        trainee's text out of ``system_instruction`` is what prevents a trainee
        from addressing the assessor and awarding themselves a score.

        ``response_schema`` constrains the reply to the ``AIResponse`` shape at
        the API layer, so "return a different JSON shape" stops being something
        a trainee can ask for. ``temperature=0`` keeps scoring reproducible for
        the same input, as the project's determinism requirement asks.
        """

        response = self.client.models.generate_content(
            model=settings.GEMINI_MODEL,
            contents=prompt.contents,
            config=types.GenerateContentConfig(
                system_instruction=prompt.system_instruction,
                response_mime_type="application/json",
                response_schema=AIResponse,
                temperature=0,
            ),
        )

        if not response.text:
            raise RuntimeError("AI service returned an empty response.")

        data = _extract_json(response.text)

        return AIResponse(**data)
