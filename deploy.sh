#!/usr/bin/env bash
# Auto-deploy: runs on the server every minute via cron (as ubuntu).
# Pulls main from GitHub when there are new commits and redeploys everything.
set -euo pipefail
cd /var/www/app

# "Deploy now" button in the /dev panel drops this flag to force a run
FORCE_FLAG=/var/www/app/laravel/storage/app/force-deploy

git fetch origin main --quiet
LOCAL=$(git rev-parse HEAD)
REMOTE=$(git rev-parse origin/main)
[ "$LOCAL" = "$REMOTE" ] && [ ! -f "$FORCE_FLAG" ] && exit 0
sudo rm -f "$FORCE_FLAG"

echo "=== $(date -u '+%Y-%m-%d %H:%M:%S') deploying ${REMOTE:0:9} (was ${LOCAL:0:9}) ==="
git reset --hard origin/main --quiet

# runtime dirs: owned by ubuntu (so git can always update), group-writable for www-data.
# find-based so unchanged files keep their ctime (avoids git seeing them as modified).
for d in laravel/storage laravel/bootstrap/cache laravel/database; do
  sudo find "$d" \( ! -user ubuntu -o ! -group www-data \) -exec chown ubuntu:www-data {} + 2>/dev/null || true
  sudo find "$d" ! -perm -020 -exec chmod g+w {} + 2>/dev/null || true
  # g+x على المجلدات، لا g+w وحدها: مجلد بـ 0700 كان يصير drwx-wS--- بعد
  # السطرين أعلاه — للمجموعة كتابةٌ بلا بحث. www-data يكتب ملفاً داخله ولا
  # يستطيع إنشاء مجلد فرعي. صمت هذا العطل يومين على storage/app/private/docs
  # بعد أن صار مسار الـ PDF docs/{sim}/… بدل docs/…: كل بريد مهمة يفشل ويُعاد
  # للطابور كل 15 ثانية، ولا يصل المتدرب شيء.
  sudo find "$d" -type d ! -perm -010 -exec chmod g+rx {} + 2>/dev/null || true
  sudo find "$d" -type d ! -perm -2000 -exec chmod g+s {} + 2>/dev/null || true
done

# Python agent
venv/bin/pip install -q -r requirements.txt
sudo systemctl restart legal-agent

# Laravel + frontend
cd laravel
composer install --no-dev --optimize-autoloader --no-interaction --quiet
npm ci --no-audit --no-fund >/dev/null
# .env is www-data-only (mode 600, see check.sh); vite.config.js therefore does
# not read it, and the one value the frontend needs is handed over explicitly.
VITE_APP_NAME="$(sudo grep -E "^APP_NAME=" .env | cut -d= -f2- | tr -d "\"")" npm run build >/dev/null
rm -rf node_modules
sudo -u www-data php artisan migrate --force --quiet
# انتقال لمرة واحدة: ينقل المتدربين القائمين إلى المحاكاة التي وُلّدت من تعديلات
# الرسائل القديمة. `|| true` لأن السكربت تحت `set -e` والـ Agent قد يكون في
# منتصف إعادة التشغيل — الأمر محروس بمفتاح، فتعيد دورةُ cron التالية المحاولة.
sudo -u www-data php artisan sim:adopt-legacy-overrides --quiet || true
sudo -u www-data php artisan config:cache --quiet
sudo -u www-data php artisan route:cache --quiet
sudo -u www-data php artisan view:cache --quiet

echo "=== deploy OK: $(git -C /var/www/app rev-parse --short HEAD) ==="
