# توثيق المشروع — كيف يعمل وبنية الكود

## نظرة عامة

**AI Legal Simulation** = محاكاة تدريب قانوني تجري بالكامل عبر البريد الإلكتروني الحقيقي. المتدرب لا يرى أي واجهة — يستقبل مهامًا بالبريد ويرد من صندوقه، وشخصيات بالذكاء الاصطناعي تقيّمه وترد عليه. المشرف (الأدمن) يدير كل شيء من لوحة تحكم ويب.

```
┌─────────────────┐        ┌──────────────────────────────┐        ┌─────────────────────┐
│  Vue 3 Dashboard │ ─────► │  Laravel 13                  │ ─────► │  Python Agent        │
│  (Inertia)       │  HTTP  │  auth + SQLite + SMTP/IMAP   │  HTTP  │  FastAPI + Gemini    │
│  لوحة الأدمن     │        │  + Scheduler (sim:tick)      │        │  التقييم والشخصيات   │
└─────────────────┘        └──────────┬───────────────────┘        └─────────────────────┘
                                      │ SMTP / IMAP
                                      ▼
                             📧 Gmail (صندوق المكتب)
                                      ▲
                                      │ يرد من بريده العادي
                                 👤 المتدرب
```

**تقسيم المسؤوليات:**

| المكوّن | يملك |
|---|---|
| **Python Agent** (جذر المشروع) | المهمات، الشخصيات، مستندات القضية، بناء الـ prompt، استدعاء Gemini، حساب الدرجة الموزونة — *مصدر الحقيقة للمحتوى والتقييم* |
| **Laravel** (`laravel/`) | المتدربون، المحاولات، جدولة البريد وإرساله واستقباله، ساعات العمل، تسجيل دخول الأدمن |
| **Vue Dashboard** | واجهة الأدمن فقط (لا واجهة للمتدرب إطلاقًا) |

---

## دورة الحياة الكاملة (Flow)

1. **التسجيل**: الأدمن يضيف متدربًا (اسم + بريد) من اللوحة → Laravel ينشئ صف `trainees` ويجدول رسالتين في `outbox_emails`: **رسالة ترحيب** (قالبها قابل للتعديل من اللوحة) ثم **بريد المهمة 1** بعدها بـ"فاصل المهمة التالية".
2. **الإرسال**: أمر `sim:tick` (كل 15 ثانية عبر `schedule:work`) يستدعي `SimulationEngine::dispatchDue()` → يرسل كل رسالة حان موعدها عبر SMTP بقالب HTML، ومستندات القضية مرفقة **PDF** (تُولّد بـ mPDF وتُخزّن مؤقتًا).
3. **الاستقبال**: نفس الدورة تستدعي `InboxPoller::poll()` → بحث IMAP **موجّه** (رسائل المتدربين المسجلين فقط، من تاريخ تسجيل كل متدرب) → تنظيف نص الرد من الاقتباسات وعلامات الاتجاه الخفية.
4. **التقييم**: `SimulationEngine::processIncoming()` يرسل الرد إلى الـ Agent (`POST /simulate`) → Gemini يقيّم على 4 كفاءات موزونة → الـ Agent يحسب الدرجة الكلية **في الخادم** ويشتق الحالة.
5. **التفريع**:
   - **excellent / average** (≥ 50): يُجدول رد الشخصية بعد "تأخير الرد" (مثلاً ساعتان)، ويتقدم المتدرب للمهمة التالية ويُجدول بريدها. بعد المهمة 8: `completed = true`.
   - **poor** (< 50): رد الشخصية يطلب إعادة المحاولة، والمهمة لا تتقدم.
6. **الجدولة الزمنية**: كل المواعيد تمر بـ `WorkingHours::shift()` — تُدفع داخل ساعات الدوام وخارج أيام الإجازة. **الوضع الفوري** (سويتش في اللوحة) يتجاهل كل ذلك للاختبار.
7. **المراقبة**: الأدمن يرى في اللوحة كل محاولة بدرجاتها وكفاءاتها وملاحظات المقيّم — المتدرب لا يرى أي درجات، فقط رد الشخصية داخل السياق (in-character).

### القضية التدريبية

نزاع عقد توريد: **شركة الأفق للتجارة** ضد **شركة النخبة للمعدات** — تأخير 45 يومًا، تسليم 12 من 20 وحدة تبريد، خسائر مقدرة 950,000 ريال. 8 مهمات على يومين:

| اليوم | # | المهمة | الشخصية |
|---|---|---|---|
| 1 | 1 | قضية جديدة (قراءة الملف) | خالد — الشريك الأول |
| 1 | 2 | المعلومات الناقصة | خالد |
| 1 | 3 | ضغط العميل (هل سنكسب؟) | عبدالله — العميل |
| 1 | 4 | البيانات المالية | فهد — المدير المالي |
| 2 | 5 | تحليل بنود العقد | خالد |
| 2 | 6 | طلب متسرع (إنذار فوري) | عبدالله |
| 2 | 7 | مطابقة الفاتورة | فهد |
| 2 | 8 | مذكرة التوصية النهائية | خالد |

### التقييم

4 كفاءات لكل مهمة بأوزان مختلفة (مثلاً "إدارة العميل" وزنها 45% في مهمة الضغط، و"التحليل القانوني" 50% في تحليل العقد):

- `legal_analysis` — التحليل القانوني
- `communication` — التواصل المهني وصياغة البريد
- `client_management` — إدارة العميل والتوقعات
- `professionalism` — الالتزام بالمنهجية وحدود المهمة

الدرجة = مجموع (درجة الكفاءة × وزنها)، تُحسب في الخادم لا تؤخذ من النموذج. الحالة: **excellent ≥ 80 · average 50–79 · poor < 50**. لكل حالة **رد متفرع** مختلف من الشخصية معرّف في `missions.json`.

---

## بنية الكود — Python Agent (جذر المشروع)

> ملاحظة: الاستيرادات بصيغة `app.*` — أي أن مجلد الكود يجب أن يكون اسمه `app` وقت التشغيل (أو symlink باسم `app`).

```
├── main.py                    # FastAPI app + مهمة الخلفية (غير مستخدمة مع Laravel)
├── config.py                  # الإعدادات من .env (GEMINI_API_KEY, GEMINI_MODEL)
├── data/
│   ├── missions.json          # 8 مهمات: البريد، الهدف، معايير التقييم، الأوزان، التفريع
│   ├── characters.json        # الشخصيات الثلاث: الاسم، الدور، السمات، التوقيع
│   └── documents.json         # 4 مستندات القضية (ملخص، عقد، كشف خسائر، فاتورة)
├── model/
│   ├── request.py             # SimulationRequest (mission_id, subject, body)
│   └── schemas.py             # AIResponse, EmailReply, CompetencyScores, عتبات الحالة
├── routes/
│   ├── simulation.py          # POST /simulate + GET /missions, /documents, /sessions
│   └── admin.py               # لوحة أدمن Python قديمة (استُبدلت بـ Laravel — غير مستخدمة)
├── services/
│   ├── prompt_builder.py      # بناء الـ prompt العربي: الشخصية + المستندات + التفريع + السجل
│   ├── gemini_service.py      # استدعاء Gemini + استخراج JSON بمرونة (fences/extra data)
│   ├── evaluation.py          # finalize(): الدرجة الموزونة + الحالة + next_action من التفريع
│   ├── case_data.py           # تحميل ملفات data/ والوصول إليها
│   ├── engine.py / mailer.py / store.py   # محرك بريد Python قديم (استُبدل بـ Laravel)
│   └── memory.py              # ذاكرة جلسات في RAM (لوضع /simulate المباشر)
└── static/                    # واجهة اختبار قديمة + الخطوط (غير مستخدمة في الإنتاج)
```

**أهم endpoint — `POST /simulate`:**

```json
// الطلب
{ "mission_id": 1, "subject": "رد: ...", "body": "نص رد المتدرب" }

// الاستجابة
{
  "reply": { "from": "خالد <...>", "subject": "...", "body": "...", "attachments": [] },
  "competencies": { "legal_analysis": 85, "communication": 90, "client_management": 70, "professionalism": 88 },
  "score": 86, "status": "excellent",
  "feedback": ["..."], "next_action": "انتقل إلى المهمة 2 ...",
  "mission_id": 1, "day": 1, "weights": {...}, "next_mission_id": 2
}
```

**تحصينات مهمة في الـ Agent:**
- `_extract_json()`: يتعامل مع مخرجات Gemini غير النظيفة (markdown fences، نص زائد بعد الـ JSON).
- الدرجات العشرية تُقرّب، والحقول الناقصة لها defaults — لأن السيرفر يعيد حساب score/status على أي حال.
- الـ prompt يلزم النموذج بالعربية الفصحى وبصيغة بريد، ويخصم من كفاءة التواصل إذا كتب المتدرب بغير العربية.

---

## بنية الكود — Laravel (`laravel/`)

```
laravel/
├── app/
│   ├── Models/
│   │   ├── Trainee.php            # email, name, current_mission, completed
│   │   ├── Attempt.php            # التقييم الكامل لكل رد (score, status, competencies, feedback)
│   │   ├── OutboxEmail.php        # طابور البريد الصادر (kind, send_after, sent_at, delivery)
│   │   ├── ProcessedMessage.php   # معرفات الرسائل المعالجة (منع التكرار)
│   │   └── Setting.php            # إعدادات اللوحة (defaults + get/put)
│   ├── Services/
│   │   ├── AgentClient.php        # عميل HTTP للـ Agent (missions/documents مع cache + evaluate)
│   │   ├── SimulationEngine.php   # القلب: register/processIncoming/dispatchDue/scheduleAt
│   │   ├── InboxPoller.php        # IMAP: بحث موجّه لكل متدرب + تنظيف الاقتباسات + حجز ذري
│   │   ├── WorkingHours.php       # دفع المواعيد داخل الدوام وخارج الإجازات
│   │   └── DocumentPdf.php        # توليد PDF عربي للمستندات (mPDF) مع تخزين مؤقت
│   ├── Mail/CharacterEmail.php    # Mailable: قالب HTML + مرفقات PDF + اسم عرض الشخصية
│   ├── Http/Controllers/AdminController.php   # كل API اللوحة
│   └── Console/Commands/SimTick.php           # sim:tick = poll + dispatch
├── routes/
│   ├── web.php                    # /dashboard + /api/admin/* (خلف auth)
│   ├── auth.php                   # Breeze (التسجيل العام محذوف)
│   └── console.php                # Schedule: sim:tick كل 15 ثانية withoutOverlapping
├── resources/
│   ├── js/Pages/Dashboard.vue     # اللوحة كاملة (SFC واحد)
│   ├── js/Pages/Auth/Login.vue    # صفحة الدخول بالهوية
│   ├── views/emails/character.blade.php   # قالب البريد HTML
│   ├── views/pdf/document.blade.php       # قالب PDF للمستندات
│   └── css/app.css                # الهوية: Mint #59C749 + Milky #FFFDF1 + خط ثمانية
├── database/migrations/           # الجداول الخمسة
├── tests/Feature/SimulationTest.php   # 18 اختبار feature (بـ Http::fake للـ Agent)
└── public/fonts/                  # خط ثمانية woff2
```

### جداول قاعدة البيانات

| الجدول | الغرض | أهم الأعمدة |
|---|---|---|
| `trainees` | المتدربون | `email` (unique), `current_mission`, `completed` |
| `attempts` | كل رد مُقيَّم | `mission_id`, `score`, `status`, `competencies` (json), `feedback` (json) |
| `outbox_emails` | طابور الصادر | `kind` (welcome/mission/reply), `send_after`, `sent_at`, `delivery` (smtp/dry-run) |
| `processed_messages` | منع تكرار المعالجة | `message_id` (PK) |
| `settings` | إعدادات اللوحة | key/value |
| `users` | الأدمن (Breeze) | يُزرع من `ADMIN_EMAIL`/`ADMIN_PASSWORD` |

### واجهة API اللوحة (كلها خلف تسجيل الدخول)

| Method | Endpoint | الوظيفة |
|---|---|---|
| GET | `/api/admin/status` | حالة Agent/SMTP/IMAP |
| GET/PUT | `/api/admin/settings` | إعدادات الجدولة + الوضع الفوري + قالب الترحيب |
| GET/POST | `/api/admin/trainees` | قائمة/تسجيل (التسجيل يجدول الترحيب + المهمة 1) |
| DELETE | `/api/admin/trainees/{id}` | حذف متسلسل (المحاولات والرسائل معه) |
| GET | `/api/admin/trainees/{id}/attempts` | سجل محاولات متدرب |
| GET | `/api/admin/outbox` | البريد المجدول والمرسل |
| POST | `/api/admin/outbox/{id}/send-now` | إرسال رسالة مجدولة فورًا |
| POST | `/api/admin/poll-now` | سحب الوارد فورًا |
| POST | `/api/admin/dispatch` | إرسال كل المستحق |
| POST | `/api/admin/inbound` | محاكاة رد وارد (تستخدمه الاختبارات) |

### ضمانات السلامة من التكرار (Idempotency)

المشكلة الكلاسيكية: دورة الجدولة + الأزرار اليدوية قد تعمل في نفس اللحظة. الحماية على مستوى قاعدة البيانات:

1. **الوارد**: قبل معالجة أي رسالة، `insertOrIgnore` لمعرّفها في `processed_messages` — أول عملية تُدرج تفوز، والثانية تتخطى. رسالة بلا Message-ID تُعطى معرفًا احتياطيًا (hash).
2. **الصادر**: قبل الإرسال، `UPDATE ... WHERE sent_at IS NULL` — عملية واحدة فقط تحجز الصف. فشل الإرسال يعيد الرسالة للطابور.
3. الاعتماد على جدول المعالجة لا على علامة "غير مقروء" في IMAP (قد يغيرها أي عميل بريد آخر).

### تنظيف الردود الواردة

`InboxPoller::cleanReply()` يقص من رد المتدرب: أسطر الاقتباس (`>`)، فواصل مثل `On ... wrote:` و`في ... كتب:` و`من:` — مع إزالة **علامات الاتجاه الخفية** (LRM/RLM/embedding) التي يضيفها Gmail العربي قبل هذه الأسطر.

---

## التشغيل محليًا (تطوير)

```bash
# 1) الـ Agent — استيراداته app.* فيجب تشغيله من مجلد يحوي symlink باسم app
cd AI-Legal-Simulation && python3 -m venv venv
./venv/bin/pip install fastapi uvicorn python-dotenv google-genai
echo "GEMINI_API_KEY=..." > .env
mkdir -p /tmp/als-run && ln -sfn "$(pwd)" /tmp/als-run/app
(cd /tmp/als-run && exec "$OLDPWD/venv/bin/uvicorn" app.main:app --port 8090)

# 2) Laravel
cd laravel && composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --seed          # يزرع الأدمن من ADMIN_EMAIL/ADMIN_PASSWORD
php artisan serve --port 8100       # اللوحة
php artisan schedule:work           # الجدولة (طرفية ثانية)

php artisan test                    # 18 اختبارًا
```

راجع `docs/DEPLOYMENT.md` للنشر على سيرفر إنتاج.
