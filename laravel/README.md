# لوحة تحكم المحاكاة القانونية — Laravel + Vue

الواجهة الإدارية للمحاكاة: Laravel 13 (API + بريد + جدولة + تسجيل دخول) و Vue 3 / Inertia (اللوحة)، بينما التقييم يتم عبر خدمة الـ Python Agent (FastAPI) على `AGENT_URL`.

## المعمارية

```
Vue Dashboard (Inertia) ──► Laravel (auth + SQLite + Mail + Scheduler)
                                  │ HTTP
                                  ▼
                     Python Agent /simulate (Gemini + الشخصيات + التقييم)
```

- **Laravel يملك**: المتدربين، المحاولات، صندوق الصادر المجدول، الإعدادات، الإرسال SMTP، السحب IMAP، ساعات العمل.
- **الـ Agent يملك**: المهمات والمستندات والشخصيات والتقييم (مصدر الحقيقة — لا تكرار للبيانات).

## التشغيل

```bash
# 1) شغّل الـ Python Agent أولاً (من مجلد المشروع الأصلي)
uvicorn app.main:app --port 8090

# 2) شغّل Laravel
cd laravel
php artisan serve --port 8100

# 3) شغّل الجدولة (سحب الوارد + إرسال المستحق كل دقيقة)
php artisan schedule:work
```

الدخول: `/login` — الحساب من `.env`:
`ADMIN_EMAIL=admin@legal-sim.local` / `ADMIN_PASSWORD=admin12345` (**غيّرهما**) ثم `php artisan db:seed`.

التسجيل العام معطّل — الدخول للأدمن فقط.

## البريد الحقيقي

في `.env`:

```env
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=box@gmail.com
MAIL_PASSWORD=app-password
MAIL_FROM_ADDRESS=box@gmail.com

IMAP_HOST=imap.gmail.com
IMAP_USER=box@gmail.com
IMAP_PASSWORD=app-password
```

بدونها يعمل النظام في وضع تجريبي (dry-run) وتُختبر الردود من لوحة "محاكاة رد وارد".

## الأوامر والاختبار

```bash
php artisan sim:tick        # دورة يدوية واحدة
php artisan test            # 13 اختبار feature
npm run build               # بناء الواجهة
```
