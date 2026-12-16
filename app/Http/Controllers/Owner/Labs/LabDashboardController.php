<?php

namespace App\Http\Controllers\Owner\Labs;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LabDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        // فرض: شناسه آزمایشگاه از رابطه کاربر یا فیلد lab_id استخراج می‌شود
        $labId = $user->lab_id ?? optional($user->lab)->id;

        /*
        |--------------------------------------------------------------------------
        | کوئری پایه برای اتصال به دیتابیس واقعی در مرحله بعد
        |--------------------------------------------------------------------------
        | $baseQuery = DB::table('user_lab_requests as ulr')
        |     ->where(function ($query) use ($labId) {
        |         $query->where('ulr.lab_id', $labId)
        |             ->orWhere(function ($q) {
        |                 $q->whereNull('ulr.lab_id')
        |                   ->where('ulr.status', '!=', 6);
        |             });
        |     });
        */

        // آرایه ۷ روز گذشته با مقدار صفر برای نمودار
        $chart = [
            ['day' => 'شنبه', 'count' => 0],
            ['day' => 'یکشنبه', 'count' => 0],
            ['day' => 'دوشنبه', 'count' => 0],
            ['day' => 'سه‌شنبه', 'count' => 0],
            ['day' => 'چهارشنبه', 'count' => 0],
            ['day' => 'پنجشنبه', 'count' => 0],
            ['day' => 'جمعه', 'count' => 0],
        ];

        return response()->json([
            'status' => true,
            'message' => 'اطلاعات داشبورد با موفقیت دریافت شد.',
            'data' => [
                'kpi' => [
                    'new_count' => 0,
                    'in_progress_count' => 0,
                    'ready_count' => 0,
                    'total_revenue' => 0,
                    'average_rating' => 0,
                    'weekly_trend_percent' => 0,
                ],
                'chart' => $chart,
                'recent_requests' => [
                    // ساختار هر آیتم پس از اتصال به دیتابیس:
                    // [
                    //     'id' => 1,
                    //     'code' => 'LAB-1001',
                    //     'patient_name' => 'نام بیمار',
                    //     'status' => 'new', // new | confirmed | sampled | testing | ready | completed
                    // ]
                ],
            ],
        ]);
    }
}
