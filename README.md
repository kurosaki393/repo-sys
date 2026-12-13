# نظام التقارير الفنية — نسخة مبدئية

تطبيق ويب (جوال + حاسوب) بـ PHP 8.1+ و Slim 4 و MariaDB/MySQL.
التصميم الكامل: `docs/architecture.md` في ملفات المشروع.

## التثبيت على XAMPP (ويندوز)

1. فك الملف المضغوط في: `C:\xampp\htdocs\projects\` فيصبح المجلد `C:\xampp\htdocs\projects\reports-system`
2. شغّل **Apache** و **MySQL** من لوحة XAMPP.
3. افتح phpMyAdmin: `http://localhost/phpmyadmin` ← تبويب **Import** ← اختر `database\schema.sql` ← **Go**.
   (ينشئ قاعدة `reports_system` بكل الجداول والقيود)
4. افتح موجّه الأوامر (cmd) ونفّذ:
   ```
   C:\xampp\php\php.exe C:\xampp\htdocs\projects\reports-system\scripts\install.php --demo
   ```
   `--demo` يضيف بيانات تجريبية للتجربة. للتثبيت الحقيقي احذفها وسيسألك عن اسم الإدارة والشعب وحساب المدير.
5. افتح: **http://localhost/projects/reports-system/**

### حسابات التجربة (مع `--demo`)
| المستخدم | كلمة المرور | الدور |
|---|---|---|
| admin | Admin@1234 | مدير النظام |
| tech1, eng1 | Pass@1234 | موظفون في شعبة الشبكات |
| sec1 | Pass@1234 | مدير شعبة الشبكات (الاعتماد الأول + إرسال الدفعات) |
| dept | Pass@1234 | مدير الإدارة (الاعتماد النهائي) |

### الإعدادات (`.env`)
- الاتصال بالقاعدة: افتراضي XAMPP (`root` بلا كلمة مرور). غيّره إن كان لديك كلمة مرور.
- `APP_DEBUG=true` يعرض تفاصيل الأخطاء؛ اجعله `false` عند الاستخدام الفعلي.
- يجب أن يكون امتداد **gd** مفعّلاً في `C:\xampp\php\php.ini` (سطر `extension=gd` بلا `;`) لتصغير الصور. بدونه تُحفظ الصور بحجمها الأصلي.
- لرفع صور الجوال الكبيرة: في `php.ini` اجعل `upload_max_filesize = 10M` و `post_max_size = 50M` ثم أعد تشغيل Apache.

### المهام المجدولة (جدولة المهام في ويندوز)
- **إرسال الدفعات التلقائي** كل ساعة:
  `C:\xampp\php\php.exe C:\xampp\htdocs\projects\reports-system\scripts\send-batches.php`
  (الموعد نفسه يُضبط من شاشة الإعدادات: أسبوعي/شهري/يدوي)
- **نسخة احتياطية** يومياً: `scripts\backup.bat` (القاعدة + الصور إلى `storage\backups`)

## دورة التقرير
موظف ← يرسل (إقرار بحسابه بدل التوقيع) ← مدير الشعبة يعتمد أو يعيد للموظف ← دفعة للإدارة (أسبوعي/شهري/يدوي)
← مدير الإدارة يعتمد نهائياً أو يعيد لمدير الشعبة ← المعتمد مقفل، والأدمن وحده يعيد فتحه بسبب.

## هيكل المجلدات
```
public/        المكشوف للمتصفح فقط (index.php + assets)
app/           bootstrap, routes, Db, AuthMiddleware, UserError
  Controllers/ Controller (مشترك), Auth, Dashboard, Report, Review, Admin
  Services/    Auth, AccessPolicy, Report, Workflow, Attachment, Lookup, Audit
templates/     واجهات Twig عربية
config/        settings.php
database/      schema.sql, tests/, migrations/, archive/
storage/       uploads/ (الصور), logs/
scripts/       install.php, send-batches.php, backup.bat
tests/         e2e_flow.py (اختبار المسار كاملاً)
vendor/        المكتبات (مرفقة، لا تحتاج إنترنت ولا Composer)
```

## ملاحظات
- اختُبر على PHP 8.3 + MariaDB 10.11 + Apache (مسار فرعي مثل XAMPP). XAMPP الحالي فيه MariaDB 10.4 وPHP 8.2، ويُتوقع أن يعمل (القيود والـ Triggers مدعومة منذ 10.2)، لكن لم يُجرَّب عليه بعد.
- أي تعديل لاحق على القاعدة يكون ملفاً في `database/migrations/`.
