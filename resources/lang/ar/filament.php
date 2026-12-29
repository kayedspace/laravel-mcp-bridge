<?php

declare(strict_types=1);

return [
    'tokens' => [
        'title' => 'رموز MCP',
        'columns' => [
            'name' => 'الاسم',
            'scopes' => 'الصلاحيات',
            'client' => 'العميل',
            'last_used_at' => 'آخر استخدام',
            'expires_at' => 'ينتهي في',
            'revoked_at' => 'أُلغي في',
        ],
        'placeholders' => [
            'client' => 'أي عميل',
            'never' => 'أبدًا',
            'active' => 'فعّال',
        ],
        'actions' => [
            'revoke' => 'إلغاء',
            'revoke_description' => 'يتوقف الوكيل المتصل بهذا الرمز عند طلبه التالي، ويتوقف معه ما وضعه في قائمة الانتظار.',
            'issue' => 'إصدار رمز',
        ],
        'empty' => [
            'heading' => 'لا توجد رموز بعد',
            'description' => 'أصدر رمزًا، وامنحه فقط الصلاحيات التي يحتاجها الوكيل.',
        ],
        'fields' => [
            'name' => 'الاسم',
            'name_placeholder' => 'Claude',
            'name_help' => 'الغرض من هذا الرمز، لتميّزه عن غيره لاحقًا.',
            'client' => 'العميل',
            'client_placeholder' => 'claude-code',
            'client_help' => 'الوكيل الذي سيستخدمه، ويُسجَّل في سجل النشاط.',
            'expires_at' => 'ينتهي في',
            'expires_open_help' => 'اتركه فارغًا لرمز لا ينتهي، وهذا قرار تتخذه أنت وليس الوضع المعتاد.',
            'expires_capped_help' => 'مطلوب: الرموز هنا تنتهي، ولا يتجاوز تاريخها الحد الذي يسمح به التطبيق.',
            'scopes' => 'الصلاحيات',
            'scopes_placeholder' => 'courses:read',
            'scopes_help' => 'امنح الوكيل ما يحتاجه فقط. الرمز * يشمل كل الصلاحيات، والقائمة الفارغة لا تشمل شيئًا، وهذا يكفي للأدوات التي لا تطلب صلاحية.',
        ],
        'notifications' => [
            'refused' => 'لم يُصدر الرمز',
            'issued' => 'صدر الرمز. يظهر مرة واحدة فقط.',
            'server' => ':name: :url',
        ],
    ],

    'manage' => [
        'title' => 'كل رموز MCP',
        'columns' => [
            'owner' => 'المالك',
        ],
        'empty_description' => 'لا يملك أحد رمزًا بعد.',
        'fields' => [
            'user' => 'الشخص',
            'user_help' => 'الشخص الذي يعمل الوكيل باسمه. ابحث بالبريد أو الاسم أو الرقم كاملًا.',
            'level' => 'المستوى',
            'view' => 'عرض',
            'change' => 'عرض وتعديل',
            'no_scope' => 'بلا صلاحيات: الأدوات التي لا تطلب صلاحية فقط.',
        ],
        'validation' => [
            'no_user' => 'لا يوجد مستخدم مطابق.',
            'needs_trait' => 'يحتاج نموذج المستخدم هذا إلى HasMcpTokens قبل أن يملك رمزًا.',
            'nothing_granted' => 'لا يملك هذا الشخص أيًا من صلاحيات هذا المستوى، فلن يستطيع الوكيل فعل شيء بهذا الرمز.',
        ],
    ],

    'activity' => [
        'title' => 'نشاط MCP',
        'columns' => [
            'actor' => 'من',
            'tool' => 'الأداة',
            'outcome' => 'النتيجة',
            'client' => 'العميل',
            'created_at' => 'متى',
        ],
        'outcomes' => [
            'allowed' => 'مسموح',
            'refused' => 'مرفوض',
            'failed' => 'فشل',
        ],
        'unknown' => 'غير معروف',
        'empty' => [
            'heading' => 'لا توجد طلبات بعد',
            'description' => 'يظهر هنا كل طلب يرسله وكيل، سواء سُمح به أو رُفض أو فشل.',
        ],
    ],

    'connections' => [
        'heading' => 'اتصالات OAuth',
        'columns' => [
            'client' => 'العميل',
            'person' => 'الشخص',
            'created_at' => 'تاريخ الاتصال',
            'last_used' => 'آخر استخدام',
            'expires_at' => 'ينتهي في',
        ],
        'placeholders' => [
            'unknown' => 'غير معروف',
            'never' => 'أبدًا',
        ],
        'revoke_description' => 'يؤدي هذا إلى إبطال جميع رموز الوصول والتحديث التي يحملها هذا العميل لهذا الحساب.',
        'empty' => [
            'heading' => 'لا توجد اتصالات OAuth',
            'description' => 'يظهر هنا كل عميل يسجّل الدخول عبر OAuth حتى يُلغى وصوله أو ينتهي.',
        ],
    ],

    'owners' => [
        'deleted' => 'محذوف',
    ],
];
