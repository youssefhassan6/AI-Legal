from typing import Optional

from pydantic import AliasChoices, BaseModel, Field


class SimulationRequest(BaseModel):
    session_id: Optional[str] = Field(default=None, min_length=1, max_length=100)
    # اختياري لا إلزامي: نافذة النشر تجعل لوحةً قديمة تنادي Agent جديداً، وطلبٌ
    # بلا simulation_id يجب أن يعني القضية المدمجة لا 422.
    simulation_id: Optional[str] = Field(default=None, min_length=1, max_length=60)
    mission_id: int = Field(..., ge=1)
    subject: Optional[str] = Field(default=None, max_length=300)
    body: str = Field(
        ...,
        min_length=1,
        max_length=8000,
        validation_alias=AliasChoices("body", "answer"),
    )
