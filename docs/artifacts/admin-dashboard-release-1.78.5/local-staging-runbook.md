# دليل تشغيل القبول المحلي المعزول — 1.78.5

## الغرض

تشغيل فحوص الحزمة في تثبيت WordPress مؤقت مستقل عن موقع التطوير. هذا مسار قبول محلي قابل لإعادة الإنشاء؛ لا يترك staging دائمًا ولا يثبت خصائص مضيف إنتاج أو مزود خارجي.

## ضوابط العزل

- استخدم حزم `1.78.5` وبصماتها من مجلد الحزم المعتمد.
- استخدم MariaDB مؤقتًا مخصصًا وفارغًا على منفذ غير 3306/3307، ولا توجه المشغّل إلى قاعدة الموقع.
- يجب أن يرفض المشغّل خادم قاعدة البيانات إذا وجد قاعدة مستخدم غير متوقعة.
- يعمل البريد بوضع التعطيل، وتُحجب اتصالات HTTP الخارجية، وتستخدم fixtures اصطناعية فقط.
- المشغّل ينشئ قاعدة WordPress المؤقتة وملفات الاستخراج ثم يحذفها في نهاية الجولة.
- لا تُشغّل خيارات أو سكربتات تنظيف على مسارات خارج مجلد الاختبار المؤقت.

## المتطلبات المحلية

- PHP CLI مع `mysqli`, `mbstring`, `dom`, `zip`, `gd`, `curl`, `fileinfo`.
- Node.js وChromium/Chrome وPlaywright الموجودان في مساحة العمل.
- حزمتا الإضافة والثيم مع `manifest.json` سليم.
- خادم MariaDB اختبار محلي فارغ ومخصص؛ لا تستخدم خادم WordPress المعتاد.

## تشغيل الحزمة الأساسية

من PowerShell في جذر المشروع، وبعد بدء خادم MariaDB اختبار مخصص على منفذ متاح:

```powershell
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File .\tools\build-dashboard-packages.ps1 -OutputDirectory .tmp\adm14-local-stage\source-packages
& 'C:\xampp\php\php.exe' wp-content/plugins/auto-dealership-core/tests/product-package-runner.php --isolated <PORT> .tmp\adm14-local-stage\source-packages
```

ينشئ أمر البناء ZIPs وmanifest منفصلًا لكل حزمة. قبل التشغيل، أنشئ manifest جامعًا وفق مخطط `product-package-runner.php` من حقول `package_sha256` و`file_count` و`files` في ملفي manifest؛ يجب أن تتطابق مسارات الملفات مع الأسماء داخل ZIP وبصماتها. لا تستخدم manifest قديمًا مع ZIPs جديدة. يفحص المشغّل بصمات الملفات، يثبت الحزمتين في WordPress مؤقت، ينفذ اختبار المتصفح، ويتحقق من التطابق والتنظيف. أوقف خادم الاختبار المؤقت بعد انتهاء الجولات بالطريقة التي أُنشئ بها.

## جولات متخصصة ببيانات اصطناعية

```powershell
$env:ADC_PRODUCT_APACHE_ROOT = 'C:\xampp\apache'
$env:ADC_PRODUCT_CRM_ONLY = '1'
& 'C:\xampp\php\php.exe' wp-content/plugins/auto-dealership-core/tests/product-package-runner.php --isolated <PORT> .tmp/adm14-candidate-packages
Remove-Item Env:ADC_PRODUCT_CRM_ONLY

$env:ADC_PRODUCT_FINANCE_ONLY = '1'
& 'C:\xampp\php\php.exe' wp-content/plugins/auto-dealership-core/tests/product-package-runner.php --isolated <PORT> .tmp/adm14-candidate-packages
Remove-Item Env:ADC_PRODUCT_FINANCE_ONLY

$env:ADC_PRODUCT_CATALOG_ONLY = '1'
& 'C:\xampp\php\php.exe' wp-content/plugins/auto-dealership-core/tests/product-package-runner.php --isolated <PORT> .tmp/adm14-candidate-packages
Remove-Item Env:ADC_PRODUCT_CATALOG_ONLY
Remove-Item Env:ADC_PRODUCT_APACHE_ROOT
```

استبدل `<PORT>` بمنفذ خادم الاختبار المخصص. لا تترك متغيرات الجولات المتخصصة مفعلة عند تنفيذ جولة أخرى. هذه الأوامر لا تتطلب تغيير منطق التطبيق، لكنها تتطلب خادم قاعدة بيانات فارغًا صالحًا.

## تحقق ما بعد الجولة

1. تأكد من ظهور نتيجة المتصفح الناجحة ومن نتيجة فحص manifest.
2. تحقق من أن المشغّل أعلن حذف قاعدة الاختبار وملفات التثبيت المؤقتة.
3. تحقق من خادم الاختبار المخصص أن قواعد المستخدم المؤقتة اختفت؛ لا تستعلم من قاعدة الموقع المعتادة لهذا الغرض.
4. احفظ سجلًا منقحًا يشمل التاريخ UTC، نسخة الحزم، SHA-256، أمر التشغيل بعد إخفاء أي سر، عدد التحققات والنتيجة.
5. حدّث [`local-readiness-register.md`](local-readiness-register.md) و[`acceptance.md`](acceptance.md) بالدليل فقط؛ اترك ما يتطلب اعتمادًا أو مضيفًا خارجيًا مفتوحًا.

## ما لا يثبته هذا المسار

لا يثبت تسليم البريد الحقيقي، تنفيذ cron عند مزود الاستضافة، WAF/proxy خارجي، استعادة خارج الموقع، مراجعة قانونية أو تجارية، أو اعتماد النشر. لا يُغلق ADM14-05/06/07/08/09 بالكامل بناءً على المحاكاة وحدها.

