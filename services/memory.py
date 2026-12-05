MEMORY = {}


class MemoryService:

    def save(self, session_id, mission_id, subject, body, result):

        if session_id not in MEMORY:
            MEMORY[session_id] = []

        MEMORY[session_id].append(
            {
                "mission_id": mission_id,
                "subject": subject,
                "body": body,
                "score": result.score,
                "status": result.status,
            }
        )

    def history(self, session_id):
        return MEMORY.get(session_id, [])

    def passed_missions(self, session_id):
        return {
            item["mission_id"]
            for item in self.history(session_id)
            if item["status"] in ("excellent", "average")
        }

    def is_unlocked(self, session_id, mission_id):
        if mission_id == 1:
            return True

        return (mission_id - 1) in self.passed_missions(session_id)
