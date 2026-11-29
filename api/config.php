<?php
/**
 * دفترداری — تنظیمات اتصال به پایگاه‌داده
 * اطلاعات این فایل را با مشخصات پایگاه‌داده هاست اشتراکی خود تکمیل نمایید.
 */
declare(strict_types=1);

return [
    'db' => [
        // در بیشتر هاست‌های اشتراکی، هاست پایگاه‌داده 'localhost' است
        'host'     => 'localhost',
        'port'     => 3306,
        'dbname'   => 'omkjfzsk_daftardari_db',
        'username' => 'omkjfzsk_daftardari_user',
        'password' => 'xOev$%Gd]X)}ZOyA',
        'charset'  => 'utf8mb4',
    ],
    'security' => [
        // مدت زمان اعتبار توکن نشست (به روز)
        'token_lifetime_days' => 90,
        // مبدا مجاز برای CORS (برای توسعه یا انتشار روی دامنه)
        'cors_allowed_origin' => '*',
    ]
];
