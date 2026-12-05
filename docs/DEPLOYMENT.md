# دليل النشر على VPS (إنتاج)

هذا الدليل يفترض VPS جديدًا بنظام **Ubuntu 22.04 / 24.04** ودومين مثل `sim.example.com` موجهًا إلى IP السيرفر. المكونات الثلاثة التي سنشغلها:

| المكوّن | كيف يعمل في الإنتاج | منفذه |
|---|---|---|
| Python Agent | خدمة systemd (uvicorn) | 127.0.0.1:8090 — **داخلي فقط، لا يُكشف للإنترنت** |
| Laravel | nginx + php-fpm | 443 (HTTPS) |
| الجدولة `sim:tick` | خدمة systemd (`schedule:work`) | — |

---

## 1) تجهيز السيرفر

```bash
apt update && apt upgrade -y
apt install -y nginx git unzip curl ufw \
    php8.3-fpm php8.3-cli php8.3-sqlite3 php8.3-mbstring php8.3-xml \
    php8.3-curl php8.3-zip php8.3-gd php8.3-bcmath \
    python3 python3-venv

# Composer
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Node (لبناء الواجهة على السيرفر — أو ابنِ محليًا وارفع مجلد public/build)
curl -fsSL https://deb.nodesource.com/setup_22.x | bash - && apt install -y nodejs

# جدار الحماية: SSH و HTTP/S فقط
ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw enable
```

> ملاحظة: ثبّتنا `php8.3-gd` — فتُثبّت mPDF بدون `--ignore-platform-req`.

---

## 2) جلب الكود

```bash
mkdir -p /var/www && cd /var/www
git clone <repo-url> legal-sim
cd legal-sim
```

سيصبح لديك: `/var/www/legal-sim` (الـ Agent في الجذر، ولوحة Laravel في `laravel/`).

> **مهم**: استيرادات الـ Agent بصيغة `app.*` — أنشئ symlink لتشغيله:
> ```bash
> mkdir -p /opt/legal-agent && ln -s /var/www/legal-sim /opt/legal-agent/app
> ```

---

## 3) الـ Python Agent كخدمة systemd

```bash
cd /var/www/legal-sim
python3 -m venv venv
./venv/bin/pip install fastapi uvicorn python-dotenv google-genai

# ‏.env الخاص بالـ Agent (في جذر المشروع)
cat > .env <<'ENV'
GEMINI_API_KEY=ضع_المفتاح_هنا
GEMINI_MODEL=gemini-3.1-flash-lite
ENV
chmod 600 .env
```

```bash
cat > /etc/systemd/system/legal-agent.service <<'UNIT'
[Unit]
Description=AI Legal Simulation Agent (FastAPI)
After=network.target

[Service]
User=www-data
Group=www-data
WorkingDirectory=/opt/legal-agent
ExecStart=/var/www/legal-sim/venv/bin/uvicorn app.main:app --host 127.0.0.1 --port 8090
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable --now legal-agent
curl http://127.0.0.1:8090/health   # يجب أن يرجع {"status":"ok"}
```

> **أمان**: الـ Agent يستمع على `127.0.0.1` فقط — Laravel وحده يكلمه. لا تفتحه على `0.0.0.0` أبدًا لأن `/simulate` بلا مصادقة.

---

## 4) Laravel

```bash
cd /var/www/legal-sim/laravel
composer install --no-dev --optimize-autoloader
npm ci && npm run build && rm -rf node_modules   # الواجهة تُبنى مرة واحدة

cp .env.example .env
php artisan key:generate
```

عدّل `laravel/.env` للإنتاج:

```env
APP_NAME="AI Legal Simulation"
APP_ENV=production
APP_DEBUG=false                      # حرج — لا تتركه true أبدًا
APP_URL=https://sim.example.com

DB_CONNECTION=sqlite                 # كافٍ لهذا الحجم؛ MySQL خيار متاح لاحقًا

# حساب الأدمن (غيّرهما ثم شغّل db:seed)
ADMIN_NAME="مدير المحاكاة"
ADMIN_EMAIL=admin@your-domain.com
ADMIN_PASSWORD=كلمة-مرور-قوية-وطويلة

# الـ Agent
AGENT_URL=http://127.0.0.1:8090

# الإرسال SMTP — للإنتاج يُفضَّل بريد دومين (Google Workspace/Zoho)؛ Gmail حده ~500/يوم
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=office@your-domain.com
MAIL_PASSWORD=app-password-بدون-مسافات
MAIL_FROM_ADDRESS=office@your-domain.com

# الاستقبال IMAP (نفس الصندوق)
IMAP_HOST=imap.gmail.com
IMAP_PORT=993
IMAP_USER=office@your-domain.com
IMAP_PASSWORD=app-password-بدون-مسافات

SESSION_SECURE_COOKIE=true
```

```bash
php artisan migrate --force
php artisan db:seed --force          # يزرع الأدمن
php artisan config:cache && php artisan route:cache && php artisan view:cache

# الصلاحيات
chown -R www-data:www-data /var/www/legal-sim
chmod -R 775 storage bootstrap/cache
chmod 600 .env ../.env
```

**تحقّق من الإعداد قبل أن تعتمد عليه:**

```bash
cd /var/www/legal-sim && ./check.sh env
```

يقارن الملفين بعقد البيئة في `scripts/env-schema.txt`: مفتاح مطلوب فارغ، أو
قيمة ما زالت من القالب، أو `.env` بصلاحية أوسع من `600` — كلها تفشل هنا بدل أن
تظهر لاحقًا كسلوك صامت. أشهرها: كتلة `IMAP_*` ناقصة، فلا يُسحب أي رد ولا يظهر
أي خطأ — `InboxPoller::configured()` تكتفي بإرجاع false.

---

## 5) nginx + HTTPS

```bash
cat > /etc/nginx/sites-available/legal-sim <<'NGINX'
server {
    listen 80;
    server_name sim.example.com;
    root /var/www/legal-sim/laravel/public;
    index index.php;

    client_max_body_size 10m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location ~ /\.(?!well-known) { deny all; }
}
NGINX

ln -s /etc/nginx/sites-available/legal-sim /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx

# شهادة SSL مجانية
apt install -y certbot python3-certbot-nginx
certbot --nginx -d sim.example.com --redirect
```

---

## 6) الجدولة كخدمة systemd

`sim:tick` يعمل كل 15 ثانية، لذا نشغّل `schedule:work` كخدمة دائمة (وليس cron):

```bash
cat > /etc/systemd/system/legal-scheduler.service <<'UNIT'
[Unit]
Description=AI Legal Simulation Scheduler (sim:tick)
After=network.target legal-agent.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/legal-sim/laravel
ExecStart=/usr/bin/php artisan schedule:work
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable --now legal-scheduler
```

**تحقق نهائي:**

```bash
systemctl status legal-agent legal-scheduler --no-pager
curl -s https://sim.example.com/login -o /dev/null -w '%{http_code}\n'   # 200
tail -f /var/www/legal-sim/laravel/storage/logs/laravel.log
```

افتح `https://sim.example.com` → سجّل الدخول → تأكد أن المؤشرات الثلاثة (Agent / SMTP / IMAP) خضراء → سجّل متدربًا تجريبيًا.

---

## 7) النسخ الاحتياطي

بيانات النظام في ثلاثة مواضع: قاعدة البيانات، وملفا `.env`، و**المحاكاة التي يؤلّفها المشرف**.
هذه الأخيرة (`data/simulations/`) بيانات إنتاج خارج git وخارج قاعدة البيانات معاً — لا يحفظها المستودع
ولا نسخةُ SQLite، ففقدانها يعني فقدان كل قضية كتبها المشرف من اللوحة.

```bash
cat > /etc/cron.daily/legal-sim-backup <<'CRON'
#!/bin/bash
D=/var/backups/legal-sim
mkdir -p $D
sqlite3 /var/www/legal-sim/laravel/database/database.sqlite ".backup $D/db-$(date +%F).sqlite"
cp /var/www/legal-sim/laravel/.env $D/env-laravel
cp /var/www/legal-sim/.env $D/env-agent
tar -czf $D/simulations-$(date +%F).tgz -C /var/www/legal-sim/data simulations 2>/dev/null || true
find $D -name 'db-*' -mtime +14 -delete
find $D -name 'simulations-*' -mtime +14 -delete
CRON
chmod +x /etc/cron.daily/legal-sim-backup
```

(يتطلب `apt install sqlite3`. انقل النسخ خارج السيرفر دوريًا — rclone إلى أي سحابة.)

---

## 8) التحديث (نشر نسخة جديدة)

```bash
cd /var/www/legal-sim
git pull

# الـ Agent
./venv/bin/pip install -r requirements.txt 2>/dev/null || true
systemctl restart legal-agent

# Laravel
cd laravel
composer install --no-dev --optimize-autoloader
npm ci && npm run build && rm -rf node_modules
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
systemctl restart legal-scheduler
chown -R www-data:www-data /var/www/legal-sim
```

---

## 9) قائمة تحقق الأمان

- [ ] `APP_DEBUG=false` و `APP_ENV=production`
- [ ] كلمة مرور أدمن قوية + بريد أدمن حقيقي
- [ ] الـ Agent على `127.0.0.1` فقط (تحقق: `curl http://SERVER_IP:8090/health` من خارج السيرفر يجب أن يفشل)
- [ ] `ufw` مفعّل (SSH + 80/443 فقط)
- [ ] ملفا `.env` بصلاحية `600`
- [ ] HTTPS مفعّل مع إعادة توجيه
- [ ] النسخ الاحتياطي اليومي يعمل
- [ ] App Passwords للبريد (وليست كلمة مرور الحساب)، وحساب البريد مخصص للنظام
- [ ] تسجيل الدخول العام معطّل (لا يوجد `/register`)

---

## 10) استكشاف الأخطاء

| العرض | السبب المرجح | الفحص |
|---|---|---|
| مؤشر "الـ Agent متوقف" في اللوحة | خدمة legal-agent واقعة أو `AGENT_URL` خطأ | `systemctl status legal-agent` + `curl 127.0.0.1:8090/health` |
| البريد لا يُرسل (`delivery` فاضٍ والرسالة معلقة) | بيانات SMTP خاطئة أو المنفذ محجوب | `laravel.log` + جرّب المنفذ 587 مع `MAIL_SCHEME=smtp`؛ بعض مزودي الـ VPS يحجبون 25/465 — اطلب فتحه |
| الردود لا تُلتقط | بيانات IMAP خاطئة أو الجدولة واقعة | `systemctl status legal-scheduler` + زر "سحب الوارد الآن" في اللوحة يعرض الخطأ |
| 502 من `/simulate` | مفتاح Gemini منتهٍ/خاطئ أو حظر جغرافي على API | سجل خدمة legal-agent: `journalctl -u legal-agent -n 50` |
| `The page has expired` عند الدخول | كاش config قديم بعد تعديل `.env` | `php artisan config:cache` |
| رسائل مكررة | لا يفترض حدوثها (حجز ذري) — لو ظهرت افحص وجود **أكثر من** scheduler يعمل | `ps aux | grep schedule:work` — يجب أن يكون واحدًا فقط |

**أوامر مراقبة مفيدة:**

```bash
journalctl -u legal-agent -f          # لوج الـ Agent مباشر
journalctl -u legal-scheduler -f      # لوج الجدولة
tail -f /var/www/legal-sim/laravel/storage/logs/laravel.log
sqlite3 /var/www/legal-sim/laravel/database/database.sqlite \
  "SELECT kind, subject, send_after, sent_at, delivery FROM outbox_emails ORDER BY id DESC LIMIT 10;"
```
