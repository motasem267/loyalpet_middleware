<?php

return [
    // رابط موقع ERPNext (Frappe Site)، بدون سلاش في الآخر — مثال: https://loyalpet.example.com
    'url' => env('ERPNEXT_URL'),

    // API Key/Secret على مستوى النظام — Laravel يحمل المفاتيح، ERPNext ما يعرفش عن مستخدمي الموبايل
    'api_key' => env('ERPNEXT_API_KEY'),
    'api_secret' => env('ERPNEXT_API_SECRET'),

    // إيميل حساب الـ User في ERPNext اللي الـ API Key فوق مسجل بيه (User doctype name = الإيميل)
    // — مستخدم بس لقراءة رقم هاتف التواصل (mobile_no) من حساب الربط نفسه.
    'api_user_email' => env('ERPNEXT_API_USER_EMAIL'),

    // نفس القيمة المستخدمة في webhook_secret وقت تسجيل الـ Webhook في ERPNext — للتحقق من التوقيع
    'webhook_secret' => env('ERPNEXT_WEBHOOK_SECRET'),

    // المخزن اللي التطبيق بيبيع منه — الكميات (Bin) بتتقري منه بس
    'warehouse' => env('ERPNEXT_WAREHOUSE', 'Stores - LP'),

    // إخفاء المنتجات المخلّصة وتحديد الكمية في السلة. بيتفعّل بعد أول "php artisan sync:stock"
    // — قبلها ما فيش كميات محسوبة. false = يرجع كل حاجة زي قبل (مفتاح طوارئ).
    'stock_check' => (bool) env('STOCK_CHECK_ENABLED', false),
];
