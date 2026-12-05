# Project Architecture — Tech Stack & How It Works (English)

> Arabic version with full detail: [ARCHITECTURE.md](ARCHITECTURE.md) · Production deployment: [DEPLOYMENT.md](DEPLOYMENT.md)

## What this project is

**AI Legal Simulation** is a legal-training simulation that runs **entirely over real email**. The trainee never sees any user interface: they receive missions in their normal inbox, reply from it, and AI characters evaluate the reply and answer back in character. An admin manages everything from a web dashboard.

```
┌──────────────────┐        ┌───────────────────────────────┐        ┌──────────────────────┐
│  Vue 3 Dashboard  │ ─────► │  Laravel 13                   │ ─────► │  Python Agent         │
│  (Inertia, admin) │  HTTP  │  auth + SQLite + SMTP/IMAP    │  HTTP  │  FastAPI + Gemini     │
│                   │        │  + Scheduler (sim:tick)       │        │  evaluation/characters│
└──────────────────┘        └──────────────┬────────────────┘        └──────────────────────┘
                                           │ SMTP / IMAP
                                           ▼
                                  📧 Trainee's real inbox
```

## Tech stack

| Layer | Technology | Role |
|---|---|---|
| AI Agent | **Python 3 + FastAPI + Uvicorn** | HTTP service exposing `POST /simulate` |
| LLM | **Google Gemini** (`google-genai`, default model `gemini-3.1-flash-lite`) | Scores the trainee's reply and writes the character's answer |
| Backend | **Laravel 13 (PHP 8.3)** | Trainees, attempts, email queue, scheduling, admin auth (Breeze) |
| Email in | **webklex/php-imap** | Polls the office mailbox for trainee replies |
| Email out | Laravel Mail over **SMTP** | Sends mission/welcome/character emails (HTML template) |
| PDFs | **mPDF** | Renders the Arabic case documents attached to mission emails |
| Frontend | **Vue 3 + Inertia.js + Tailwind (Vite)** | Admin dashboard (single `Dashboard.vue` page) |
| Database | **SQLite** | 6 tables: `trainees`, `attempts`, `outbox_emails`, `processed_messages`, `settings`, `users` |
| Tests | **PHPUnit 12** | 18 feature tests, Agent mocked with `Http::fake` |

## The three components

### 1. Python Agent (repo root) — content & evaluation

The single source of truth for the training content:

- `data/missions.json` — the 8 missions: email text, goal, evaluation criteria, competency weights, and branched replies per outcome.
- `data/characters.json` — the 3 characters: **Khaled** (senior partner), **Abdullah** (the client), **Fahad** (CFO).
- `data/documents.json` — the 4 case documents (case summary, contract, loss statement, invoice).
- `services/prompt_builder.py` — builds the Arabic prompt: character persona + documents + branching rules + history.
- `services/gemini_service.py` — calls Gemini and extracts JSON defensively (handles markdown fences, trailing text).
- `services/evaluation.py` — `finalize()`: recomputes the weighted score **on the server** (never trusts the model's math) and derives the status.

**`POST /simulate`** takes `{mission_id, subject, body}` and returns the in-character reply, 4 competency scores (`legal_analysis`, `communication`, `client_management`, `professionalism`), the weighted total, the status (**excellent ≥ 80 · average 50–79 · poor < 50**), feedback for the admin, and the next mission id.

### 2. Laravel (`laravel/`) — operations

Owns everything operational. Key services in `app/Services/`:

- `SimulationEngine` — the heart: registers trainees, processes incoming replies, dispatches due emails, schedules future ones.
- `InboxPoller` — targeted IMAP search (only registered trainees, only since each trainee's registration), strips quoted text and the hidden RTL direction marks Arabic Gmail injects.
- `AgentClient` — HTTP client for the Python Agent (missions/documents cached, `evaluate` per reply).
- `WorkingHours` — shifts every scheduled send into business hours and out of holidays (an "immediate mode" toggle bypasses this for testing).
- `DocumentPdf` — generates the Arabic PDFs with mPDF, cached.

The `sim:tick` console command runs **every 15 seconds** (via `schedule:work`, `withoutOverlapping`) and does two things: send every due email in `outbox_emails` over SMTP, and poll IMAP for new replies.

### 3. Vue Dashboard — admin only

One Inertia page (`resources/js/Pages/Dashboard.vue`) behind Breeze login (public registration removed; the admin user is seeded from `ADMIN_EMAIL`/`ADMIN_PASSWORD`). The admin registers trainees, edits schedule settings and the welcome template, watches the outbox, and reads every attempt's scores, competencies, and evaluator feedback. **Trainees never see grades** — only the character's in-character email reply.

## How it works, end to end

1. **Register** — admin adds a trainee (name + email). Laravel creates the `trainees` row and queues two emails in `outbox_emails`: a welcome message, then mission 1 after the configured gap.
2. **Send** — `sim:tick` → `SimulationEngine::dispatchDue()` sends every due email over SMTP with the case documents attached as PDFs.
3. **Receive** — the same tick → `InboxPoller::poll()` finds the trainee's reply via IMAP and cleans it.
4. **Evaluate** — `SimulationEngine::processIncoming()` posts the reply to the Agent's `/simulate`; Gemini scores it on the 4 weighted competencies.
5. **Branch** —
   - **excellent / average** (score ≥ 50): the character's reply is scheduled after the configured delay and the trainee advances; mission 8 done → `completed = true`.
   - **poor** (< 50): the character asks for another attempt; the mission does not advance.
6. **Schedule** — every send time passes through `WorkingHours::shift()`.
7. **Monitor** — the admin watches everything live from the dashboard.

### The training case

A supply-contract dispute: **Al-Ufuq Trading vs. Al-Nukhba Equipment** — 45-day delay, 12 of 20 cooling units delivered, ~950,000 SAR estimated losses. 8 missions over 2 days, each owned by one character (case intake, missing information, client pressure, financials, contract-clause analysis, rushed demand, invoice reconciliation, final recommendation memo).

## Reliability guarantees

The scheduler loop and the dashboard's manual buttons can run at the same moment, so duplicate protection lives at the **database level**, not in application logic:

- **Inbound**: before processing a message, `insertOrIgnore` its Message-ID into `processed_messages` — the first writer wins, the second skips. Messages without a Message-ID get a hash fallback.
- **Outbound**: `UPDATE ... WHERE sent_at IS NULL` atomically claims the row — only one process can send it; a failed send returns it to the queue.
- IMAP "unread" flags are deliberately **not** trusted (any other mail client can flip them).

## Running locally

Three terminals — see the [README](../README.md) for the full commands:

```bash
# 1) Agent (imports are app.* — run from a dir containing an `app` symlink)
uvicorn app.main:app --port 8090

# 2) Dashboard
cd laravel && php artisan serve --port 8100

# 3) Scheduler
cd laravel && php artisan schedule:work
```
