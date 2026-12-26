<?php

return [
    'signin' => [
        'login' => 'سجّل الدخول عبر :provider باسم :name',
        'refused' => 'رُفض تسجيل الدخول عبر :provider (:why)',
        'create' => 'أنشأ الحساب :username عبر :provider',
        'link' => 'ربط :provider باسم :name',
        'link-email' => 'رُبط :provider باسم :name بعد تأكيد عنوان البريد',
        'unlink' => 'ألغى ربط :provider (:name)',
        'settings' => 'غيّر مكان أزرار تسجيل الدخول',
        'provider' => [
            'create' => 'أضاف مزوّد الدخول :provider',
            'update' => 'غيّر مزوّد الدخول :provider (:changed)',
            'delete' => 'حذف مزوّد الدخول :provider، عدد المرتبطين: :people',
        ],
        'release' => 'سمح لـ :name لدى :provider مجددًا',
        'passkey' => [
            'login' => 'سجّل الدخول بمفتاح المرور :name',
            'refused' => 'رُفض تسجيل الدخول بمفتاح المرور :name',
            'create' => 'أضاف مفتاح المرور :name',
            'delete' => 'أزال مفتاح المرور :name',
        ],
        'passkeys-on' => 'شغّل مفاتيح المرور',
        'passkeys-off' => 'أوقف مفاتيح المرور',
        'found-kept' => 'أبقى على مزوّدي الدخول من تثبيت سابق',
        'found-deleted' => 'حذف مزوّدي الدخول من تثبيت سابق',
    ],
];
