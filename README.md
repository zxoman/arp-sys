# arp_sys — نظام إدارة الحركة العقارية

نظام داخلي لإدارة الحركة العقارية (مباني، وحدات، عملاء، حجوزات، عقود، تحصيلات وتقارير)، بواجهة عربية RTL.

- `backend/` — Laravel 12، واجهة برمجية فقط تحت `/api/v1`، مصادقة Sanctum، سجل تدقيق.
- `front/` — React 19 + Vite + Tailwind CSS v4 (نموذج Figma Make)؛ صفحات الحركة والتقارير الموصولة تعمل على الـAPI.
- `AGENTS.md` (في الجذر) — دليل سريع للمشروع. تفاصيل الخادم في `backend/AGENTS.md` و`backend/docs/BRIEF.md`،
  والواجهة في `front/AGENTS.md`.

## المتطلبات

- PHP 8.2+ وComposer، MariaDB/MySQL 10.4+ (الهدف MySQL 8)
- Node.js 20+ وnpm

## تشغيل محلي بأمر واحد

```bash
./run.sh            # قاعدة بيانات محلية (MariaDB) + الـAPI :8000 + الواجهة :8443
./run.sh status     # اللي شغّال دلوقتي
./run.sh stop       # إيقاف الكل
./run.sh restart    # إعادة التشغيل
```

`run.sh` في جذر المشروع يشغّل الحزمة كاملة محليًا: قاعدة البيانات في `/tmp/opencode` (اتعمل لها
`migrate --seed` أول مرة فقط، فالمدير `admin / password123`)، ثم الـAPI عبر `backend/scripts/serve.sh`،
ثم واجهة Vite. لو ميناء مشغول: `API_PORT=8001 ./run.sh`. السجلات في `/tmp/opencode/*.log`.
لا يلمس السيرفر الحقيقي ولا ملفات المشروع.

## تشغيل الخادم

```bash
cd backend
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed        # ينشئ أول مدير: admin / password123
./scripts/serve.sh                # http://127.0.0.1:8000
```

## تشغيل الواجهة

```bash
cd front
npm install
npm run dev                       # http://localhost:8443 (يوجّه /api إلى 127.0.0.1:8000)
```

## النشر على خادم

خادم واحد يشغّل nginx: الواجهة المبنية (`front/dist`) كملفات ثابتة، والـAPI عبر PHP-FPM على المسار
`/api/`. لا حاجة إلى Node على الخادم. الخطوات كاملة (الحزم، قاعدة البيانات، `.env`، nginx، بناء الواجهة،
التحديث لاحقًا) في `backend/docs/DEPLOY.md`.

```bash
./deploy.sh                 # يسحب آخر master ← يبني الواجهة ← ينشر على 192.168.1.50
./deploy.sh --dry-run       # اعرض كل خطوة بدون أي تغيير
```

السكربت `deploy.sh` في جذر المشروع: يحدّث نسختك المحلية من GitHub، يشغّل `tsc` + بناء
`front/dist` (الخادم بلا Node)، ثم **يأخذ نسخة احتياطية من قاعدة البيانات قبل أي تعديل على الخادم**
(`backup:run` + `backup:verify` + نسخة محلية في `~/arp-deploy-backups/`)، ثم على الخادم: `git pull`
و`composer install --no-dev` و`migrate --force` و`optimize`، وينسخ الواجهة ويضبط الأذونات، وأخيرًا
يفحص الموقع والـAPI. لو الدخول بكلمة مرور: `SSH_PASS=... ./deploy.sh`.

السيرفر متاح بالاسم المحلي **http://aqar.lan/** كذلك (dnsmasq على السيرفر يوزّعه على الشبكة) —
تفاصيله وطريقة تفعيله على كل الأجهزة في `backend/docs/DEPLOY.md` قسم «A local domain».

## الاختبارات والجودة

```bash
cd backend
php artisan test                  # 187 اختبار Pest (وحدات + ميزات)
vendor/bin/pint                   # تنسيق الكود
```

### اختبار النظام الكامل (end-to-end)

`system:test` يمشي على النظام كله عبر HTTP حقيقي على قاعدة بيانات منفصلة: الدخول، المباني والوحدات
(وتعديل كل الحقول)، العملاء والحجوزات والعقود والإيصالات والأقساط، الإلغاء/المرتجع، كل التقارير،
حذف العميل المتسلسل، الإعدادات والمستخدمين والسجل، والنسخ الاحتياطي.

```bash
# يحتاج API شغّالًا على نفس قاعدة الاختبار
PORT=8002 DB_DATABASE=arp_sys_test ./backend/scripts/serve.sh &
cd backend
DB_DATABASE=arp_sys_test SYSTEM_TEST_BASE_URL=http://127.0.0.1:8002 php artisan system:test --quick
DB_DATABASE=arp_sys_test SYSTEM_TEST_BASE_URL=http://127.0.0.1:8002 php artisan system:test --full   # + تجربة استرجاع
```

التقارير تُكتب في `backend/storage/app/system-test-reports/`. الحماية (`SafetyGuard`) تمنع التشغيل على
`APP_ENV=production` أو على قاعدة ليست «test».

## النسخ الاحتياطي

```bash
cd backend
php artisan backup:run --prune     # نسخة الآن + تدوير القديم
php artisan backup:list            # الموجود
php artisan backup:verify          # فحص سلامة الأرشيفات
php artisan backup:restore --latest --force
```

كل نسخة أرشيف `.tar.gz` في `storage/app/backups` فيه قاعدة البيانات + مفاتيح `.env` الحساسة + بيان
(counts). على السيرفر: `sudo backend/scripts/install-backup-timer.sh` يثبّت `arp-backup.timer` يوميًا.
التفاصيل في `backend/docs/BACKUPS.md`.

```bash
cd front
npx tsc --noEmit
npm run build
```

## ملاحظات

- كل المبالغ `DECIMAL(14,2)` وتُحسب عبر `MoneyCalculator`؛ البيانات المالية لا تُحذف، بل تُلغى بسبب.
- لا تُرفع ملفات `.env` أو الأسرار؛ انظر `.gitignore` في كل مجلد.
- لا يُنشأ أي commit أو نشر دون طلب صريح.
