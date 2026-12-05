from typing import Dict, List, Literal, Optional

from pydantic import BaseModel, ConfigDict, Field, field_validator

Status = Literal["excellent", "average", "poor"]

COMPETENCY_KEYS = (
    "legal_analysis",
    "communication",
    "client_management",
    "professionalism",
)

STATUS_THRESHOLDS = {
    "excellent": 80,
    "average": 50,
}


def status_from_score(score: int) -> Status:
    if score >= STATUS_THRESHOLDS["excellent"]:
        return "excellent"

    if score >= STATUS_THRESHOLDS["average"]:
        return "average"

    return "poor"


class EmailReply(BaseModel):
    model_config = ConfigDict(populate_by_name=True)

    sender: str = Field(..., alias="from", min_length=1)
    subject: str = Field(..., min_length=1)
    body: str = Field(..., min_length=1)
    attachments: List[str] = Field(default_factory=list)


class CompetencyScores(BaseModel):
    legal_analysis: int = Field(..., ge=0, le=100)
    communication: int = Field(..., ge=0, le=100)
    client_management: int = Field(..., ge=0, le=100)
    professionalism: int = Field(..., ge=0, le=100)

    @field_validator("*", mode="before")
    @classmethod
    def round_numbers(cls, value):
        if isinstance(value, float):
            return round(value)

        return value

    def weighted_score(self, weights: Dict[str, float]) -> int:
        total = sum(
            getattr(self, key) * weights.get(key, 0)
            for key in COMPETENCY_KEYS
        )

        return max(0, min(100, round(total)))


class AIResponse(BaseModel):
    reply: EmailReply
    competencies: CompetencyScores
    score: int = Field(default=0, ge=0, le=100)
    status: Status = "average"
    feedback: List[str] = Field(default_factory=list)
    next_action: str = ""

    @field_validator("feedback", mode="before")
    @classmethod
    def normalize_feedback(cls, value):
        if isinstance(value, str):
            return [value]

        return value

    @field_validator("score", mode="before")
    @classmethod
    def round_score(cls, value):
        if isinstance(value, float):
            return round(value)

        return value


class SimulationResult(AIResponse):
    mission_id: int
    day: int
    weights: Dict[str, float]
    next_mission_id: Optional[int] = None

    # Advisory only: the trainee's reply appeared to be addressing the assessor
    # rather than the character. Surfaced to administrators and never used to
    # reject a submission or change a score.
    #
    # It lives here rather than on AIResponse deliberately. AIResponse is the
    # fixed model output contract and is also handed to Gemini as the response
    # schema; SimulationResult is the envelope this service adds around it, so
    # extending it costs nothing and keeps the contract from drifting.
    injection_flagged: bool = False
