<?php

use App\Http\Controllers\Api\AnalyticsController;
use Illuminate\Support\Facades\Route;

/*
| AI analitik uchun faqat o'qiladigan API (docs/api/ANALYTICS_API.md). Kirish — xizmat akkaunti tokeni
| (Sozlamalar → API kirish), faqat GET; har bir murojaat jurnalga yoziladi. Boshqa yo'llar yo'q.
*/

Route::prefix('v1/analytics')->middleware([\App\Http\Middleware\AnalyticsApiAuth::class, 'throttle:analytics'])
    ->controller(AnalyticsController::class)->group(function () {
        Route::any('/', 'meta');
        Route::any('meta', 'meta');
        Route::any('districts', 'districts');
        Route::any('staff', 'staff');
        Route::any('attendance', 'attendance');
        Route::any('checkins', 'checkins');
        Route::any('outside-attempts', 'outside');
        Route::any('tasks', 'tasks');
        Route::any('summary', 'summary');
    });
