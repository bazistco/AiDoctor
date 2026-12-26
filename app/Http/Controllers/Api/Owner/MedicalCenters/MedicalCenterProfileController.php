<?php
// app/Http/Controllers/Api/Owner/MedicalCenters/MedicalCenterProfileController.php

namespace App\Http\Controllers\Api\Owner\MedicalCenters;

use App\Http\Controllers\Controller;
use App\Services\FinnotechService;
use App\Services\Payment\OrderService;
use App\Services\Payment\PaymentService;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Kavenegar\KavenegarApi;

class MedicalCenterProfileController extends Controller
{
    use ApiResponse;

    /**
     * کد بابت حق اشتراک مرکز درمانی در جدول orders
     */
    private const MEDICAL_CENTER_SUBSCRIPTION_REASON_ID = 14;

    public function finance(Request $request)
    {
        $userId = auth()->id();
        $period = $request->input('period', 'month');
        $wallet = DB::table('wallets')->where('user_id', $userId)->first();
        $query  = DB::table('wallet_transactions')
            ->leftJoin('orders', function ($join) {
                $join->on('wallet_transactions.subject_id', '=', 'orders.id')
                    ->where('wallet_transactions.type', '=', 1)
                    ->where('wallet_transactions.subject_type', '=', 2)
                    ->where('orders.reason_id', '=', 4);
            })
            ->select(
                'wallet_transactions.*',
                'orders.reason_ref'
            )
            ->where('wallet_transactions.wallet_id', $wallet->id);

        // فیلتر زمانی
        $now = Carbon::now();
        if ($period === 'day') {
            $query->whereDate('wallet_transactions.created_at', $now->toDateString());
        } elseif ($period === 'week') {
            $query->where('wallet_transactions.created_at', '>=', $now->subDays(7));
        } elseif ($period === 'month') {
            $query->where('wallet_transactions.created_at', '>=', $now->subDays(30));
        }

        $transactions = $query->orderBy('wallet_transactions.created_at', 'desc')->get();

        // محاسبه مجموع واریزی‌ها (type = 1)
        $totalIncome = $transactions->where('wallet_transactions.type', 1)->sum('amount');

        // فرمت کردن داده‌ها برای فرانت‌اند
        $rows = $transactions->map(function ($trx) {
            return [
                'id'          => $trx->id,
                'code'        => 'TRX-' . $trx->id,
                'amount'      => (float) $trx->amount,
                'type'        => (int) $trx->type,
                'description' => $trx->description ?? 'تراکنش سیستمی',
                'date'        => Carbon::parse($trx->created_at)->format('Y-m-d H:i:s'),
                'reason_ref'  => $trx->reason_ref ?? null,
            ];
        })->values();

        return response()->json([
            'status' => 200,
            'data'   => [
                'balance'     => $wallet->balance,
                'totalIncome' => $totalIncome,
                'rows'        => $rows,
            ],
        ]);
    }

    public function show(Request $request)
    {
        $centerId = $this->resolveMedicalCenterId($request);

        $center = DB::table('medical_centers_info')
            ->where('user_id', $centerId)
            ->first();

        if (!$center) {
            return $this->success(null);
        }

        $toStorageUrl = function (?string $path): ?string {
            if (empty($path)) {
                return null;
            }
            return str_starts_with($path, 'http')
                ? $path
                : 'https://api.mediraai.com/storage/' . ltrim($path, '/');
        };

        $data = (array) $center;
        $data['image_url'] = $toStorageUrl($center->image ?? null);

        // وضعیت اشتراک (برای SubscriptionGuard)
        $data['has_paid_subscription'] = (bool) ($center->has_paid_subscription ?? false);
        $data['subscription_paid_at']  = $center->subscription_paid_at ?? null;

        // وضعیت مدارک و احراز هویت (برای DocumentsGuard)
        $data['has_uploaded_documents']    = (bool) ($center->has_uploaded_documents ?? false);
        $data['document_status']           = $center->document_status ?? 'not_uploaded';
        $data['document_rejection_reason'] = $center->document_rejection_reason ?? null;

        // اطلاعات مدیر و وضعیت شاهکار
        $data['manager_national_code']     = $center->manager_national_code ?? null;
        $data['manager_phone']             = $center->manager_phone ?? null;
        $data['is_national_code_verified'] = (bool) ($center->is_national_code_verified ?? false);

        $data['national_card_image']         = $toStorageUrl($center->national_card_image ?? null);
        $data['business_license_image']      = $toStorageUrl($center->business_license_image ?? null);
        $data['establishment_license_image'] = $toStorageUrl($center->establishment_license_image ?? null);

        $data['documents'] = [
            'national_card'         => $data['national_card_image'],
            'business_license'      => $data['business_license_image'],
            'establishment_license' => $data['establishment_license_image'],
        ];

        return $this->success($data);
    }

    public function update(Request $request)
    {
        $centerId = $this->resolveMedicalCenterId($request);

        $rules = [
            'name'                  => 'sometimes|required|string|max:255',
            'phone'                 => 'nullable|string|max:30',
            'license_number'        => 'nullable|string|max:100',
            'technical_manager'     => 'nullable|string|max:255',
            'work_hours'            => 'nullable|string|max:255',
            'address'               => 'nullable|string|max:1000',
            'description'           => 'nullable|string|max:2000',
            'home_acceptance'       => 'nullable|in:0,1',
            'in_person_acceptance'  => 'nullable|in:0,1',
            'status'                => 'nullable|in:0,1',
            'lat'                   => 'nullable|numeric',
            'lng'                   => 'nullable|numeric',
            'remove_image'          => 'nullable|in:0,1,true,false',
        ];

        if ($request->hasFile('image')) {
            $rules['image'] = 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096';
        } else {
            $rules['image'] = 'nullable|string|max:255';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return $this->error('داده‌های ورودی نامعتبر است', 422, $validator->errors());
        }

        $validated = $validator->validated();
        unset($validated['image'], $validated['remove_image']);

        $existing = DB::table('medical_centers_info')->where('user_id', $centerId)->first();

        // مدیریت آپلود یا حذف تصویر پروفایل روی دیسک public
        if ($request->hasFile('image')) {
            if ($existing && !empty($existing->image) && !str_starts_with($existing->image, 'http')) {
                Storage::disk('public')->delete($existing->image);
            }
            $validated['image'] = $request->file('image')->store("medical_centers/avatars/{$centerId}", 'public');

            if (Schema::hasColumn('medical_centers_info', 'is_avatar_verified')) {
                $validated['is_avatar_verified'] = 0;
            }
        } elseif (filter_var($request->input('remove_image'), FILTER_VALIDATE_BOOLEAN)) {
            if ($existing && !empty($existing->image) && !str_starts_with($existing->image, 'http')) {
                Storage::disk('public')->delete($existing->image);
            }
            $validated['image'] = null;
        }

        // فیلتر کردن کلیدها بر اساس ستون‌های واقعی موجود در جدول medical_centers_info
        $tableColumns = Schema::getColumnListing('medical_centers_info');
        $updateData = array_intersect_key($validated, array_flip($tableColumns));

        if (in_array('updated_at', $tableColumns, true)) {
            $updateData['updated_at'] = now();
        }

        DB::table('medical_centers_info')->updateOrInsert(
            ['user_id' => $centerId],
            $updateData
        );

        return $this->show($request);
    }


    public function dashboard(Request $request)
    {
        $userId = $request->user()->id;

        // استخراج نام و وضعیت از جدول medical_centers_info
        $center = DB::table('medical_centers_info')
            ->where('user_id', $userId)
            ->select('name', 'status')
            ->first();

        if (!$center) {
            return response()->json([
                'status'  => 404,
                'message' => 'اطلاعات مرکز درمانی یافت نشد',
            ], 404);
        }

        // چارت ۷ روز اخیر با مقادیر پیش‌فرض 0
        $chartData = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i);
            $chartData[] = [
                'day'   => $date->locale('fa')->isoFormat('dddd'),
                'date'  => $date->toDateString(),
                'count' => 0,
            ];
        }

        return response()->json([
            'status' => 200,
            'data'   => [
                'profile' => [
                    'name'        => $center->name ?? 'مرکز درمانی',
                    'isAvailable' => (bool) ($center->status == 1),
                    'status'      => (int) ($center->status ?? 0),
                    'rating'      => 0,
                ],
                'stats' => [
                    'newCount'           => 0,
                    'todayVisits'        => 0,
                    'completedThisMonth' => 0,
                    'revenue'            => 0,
                ],
                'chartData'      => $chartData,
                'recentRequests' => [],
            ],
        ], 200);
    }

    /**
     * تاگل وضعیت (0 / 1) فیلد status در جدول medical_centers_info
     */
    public function toggleStatus(Request $request)
    {
        $userId = $request->user()->id;

        $center = DB::table('medical_centers_info')
            ->where('user_id', $userId)
            ->first();

        if (!$center) {
            return response()->json([
                'status'  => 404,
                'message' => 'اطلاعات مرکز درمانی یافت نشد',
            ], 404);
        }

        if ($request->has('status')) {
            $newStatus = filter_var($request->input('status'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        } else {
            $newStatus = ($center->status == 1) ? 0 : 1;
        }

        DB::table('medical_centers_info')
            ->where('user_id', $userId)
            ->update([
                'status'     => $newStatus,
                'updated_at' => now(),
            ]);

        return response()->json([
            'status'  => 200,
            'message' => $newStatus == 1 ? 'وضعیت با موفقیت فعال شد.' : 'وضعیت با موفقیت غیرفعال شد.',
            'data'    => [
                'status'      => $newStatus,
                'isAvailable' => (bool) ($newStatus == 1),
            ],
        ], 200);
    }

    // =========================================================================
    // اشتراک مرکز درمانی (reason_id = 14)
    // =========================================================================

    public function paySubscriptionFee(Request $request, OrderService $orderService, PaymentService $paymentService)
    {
        $centerId = $this->resolveMedicalCenterId($request);

        if (!$centerId) {
            return response()->json([
                'success' => false,
                'message' => 'شناسه مرکز درمانی یافت نشد.',
            ], 404);
        }

        $center = DB::table('medical_centers_info')
            ->where('user_id', $centerId)
            ->first();

        if (!$center) {
            return response()->json([
                'success' => false,
                'message' => 'ابتدا اطلاعات پروفایل مرکز درمانی را تکمیل کنید.',
            ], 404);
        }

        if ((bool) ($center->has_paid_subscription ?? false)) {
            return response()->json([
                'success' => false,
                'message' => 'شما قبلاً حق اشتراک مرکز درمانی را پرداخت کرده‌اید.',
            ], 400);
        }

        // مبلغ حق اشتراک (در محیط تست 15000، برای پروداکشن مبلغ نهایی را جایگزین کنید)
        $feeAmount = 14990000;

        DB::beginTransaction();
        try {
            $orderResult = $orderService->createOrReuse(
                userId:      $centerId,
                reasonId:    self::MEDICAL_CENTER_SUBSCRIPTION_REASON_ID,
                reasonRef:   $centerId,
                amount:      $feeAmount,
                description: 'حق اشتراک عضویت مرکز درمانی'
            );

            $callbackUrl = 'https://mediraai.com/api/pg/call_back';

            $paymentResult = $paymentService->initiate(
                orderId:     $orderResult['order_id'],
                userId:      $centerId,
                callbackUrl: $callbackUrl
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'انتقال به درگاه...',
                'data'    => [
                    'payment_url' => $paymentResult['payment_url'],
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('MedicalCenter paySubscriptionFee error', [
                'medical_center_id' => $centerId,
                'error'             => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'خطا در ایجاد سفارش پرداخت اشتراک.',
            ], 500);
        }
    }

    // =========================================================================
    // مدارک و احراز هویت مدیر مرکز درمانی (OTP + شاهکار)
    // =========================================================================

    public function getDocumentsStatus(Request $request)
    {
        $centerId = $this->resolveMedicalCenterId($request);
        $center   = DB::table('medical_centers_info')->where('user_id', $centerId)->first();

        if (!$center) {
            return response()->json([
                'status'                    => 'not_uploaded',
                'manager_national_code'     => null,
                'manager_phone'             => null,
                'is_national_code_verified' => false,
                'rejection_reason'          => null,
                'documents'                 => null,
            ]);
        }

        $getFileType = function ($path) {
            if (!$path) {
                return null;
            }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            return in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) ? 'image' : 'pdf';
        };

        $makeDocMeta = function (?string $path, string $type) use ($getFileType) {
            return [
                'exists'       => !empty($path),
                'type'         => $getFileType($path),
                'download_url' => !empty($path)
                    ? secure_url('/api/owner/medical-center/documents/download?type=' . $type)
                    : null,
            ];
        };

        return response()->json([
            'status'                    => $center->document_status ?? 'not_uploaded',
            'manager_national_code'     => $center->manager_national_code ?? null,
            'manager_phone'             => $center->manager_phone ?? null,
            'is_national_code_verified' => (bool) ($center->is_national_code_verified ?? false),
            'rejection_reason'          => $center->document_rejection_reason ?? null,
            'documents'                 => [
                'national_card'         => $makeDocMeta($center->national_card_image ?? null, 'national_card'),
                'business_license'      => $makeDocMeta($center->business_license_image ?? null, 'business_license'),
                'establishment_license' => $makeDocMeta($center->establishment_license_image ?? null, 'establishment_license'),
            ],
        ]);
    }

    public function sendManagerOtp(Request $request)
    {
        $centerId = $this->resolveMedicalCenterId($request);

        $phone        = $this->normalizeIranPhone($request->input('manager_phone'));
        $nationalCode = $this->cleanDigits($request->input('manager_national_code'));

        $request->merge([
            'manager_phone'         => $phone,
            'manager_national_code' => $nationalCode,
        ]);

        $validator = Validator::make($request->all(), [
            'manager_phone'         => ['required', 'string', 'regex:/^09\d{9}$/'],
            'manager_national_code' => [
                'required',
                'string',
                'digits:10',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (!$this->isValidIranianNationalCode($value)) {
                        $fail('کد ملی واردشده معتبر نیست.');
                    }
                },
            ],
        ], [
            'manager_phone.required'         => 'وارد کردن شماره موبایل مدیر مرکز درمانی الزامی است.',
            'manager_phone.regex'            => 'فرمت شماره موبایل معتبر نیست (مثال: 09123456789).',
            'manager_national_code.required' => 'وارد کردن کد ملی مدیر مرکز درمانی الزامی است.',
            'manager_national_code.digits'   => 'کد ملی باید دقیقاً ۱۰ رقم باشد.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => collect($validator->errors()->all())->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // ۱. بررسی وضعیت فعلی مرکز درمانی
        $existingCenter = DB::table('medical_centers_info')
            ->where('user_id', $centerId)
            ->first();

        if ($existingCenter && ($existingCenter->document_status ?? null) === 'approved') {
            return response()->json([
                'status'  => false,
                'message' => 'مدارک شما قبلاً تأیید شده است و امکان تغییر اطلاعات هویتی مدیر وجود ندارد.',
            ], 403);
        }

        if (
            $existingCenter &&
            (bool) ($existingCenter->is_national_code_verified ?? false) &&
            $existingCenter->manager_phone === $phone &&
            $existingCenter->manager_national_code === $nationalCode
        ) {
            return response()->json([
                'status'           => 200,
                'message'          => 'این شماره موبایل و کد ملی قبلاً با موفقیت احراز شده است.',
                'already_verified' => true,
                'data'             => [
                    'is_national_code_verified' => true,
                    'manager_phone'             => $phone,
                    'manager_national_code'     => $nationalCode,
                ],
            ]);
        }

        // ۲. محدودیت سقف درخواست ساعتی برای جلوگیری از SMS Bombing
        $hourlyLimitKey = "medical_center_manager_otp_hourly:{$centerId}";
        $hourlyCount    = (int) Cache::get($hourlyLimitKey, 0);

        if ($hourlyCount >= 10) {
            return response()->json([
                'status'  => false,
                'message' => 'تعداد درخواست‌های کد تأیید شما در یک ساعت گذشته به سقف مجاز رسیده است. لطفاً ساعتی دیگر تلاش کنید.',
            ], 429);
        }

        // ۳. قفل اتمیک Cooldown (۱۲۰ ثانیه)
        $cooldownSeconds = 120;
        $cooldownKey     = "medical_center_manager_otp_cooldown:{$centerId}";
        $cooldownUntil   = now()->addSeconds($cooldownSeconds)->timestamp;

        if (!Cache::add($cooldownKey, $cooldownUntil, now()->addSeconds($cooldownSeconds))) {
            $existingUntil = (int) Cache::get($cooldownKey, now()->timestamp);
            $retryAfter    = max(1, $existingUntil - now()->timestamp);

            return response()->json([
                'status'      => false,
                'message'     => "لطفاً {$retryAfter} ثانیه دیگر برای دریافت مجدد کد تأیید صبر کنید.",
                'retry_after' => $retryAfter,
            ], 429);
        }

        // ۴. تولید کد ۴ رقمی ایمن
        $code = (string) random_int(1000, 9999);

        // ۵. ارسال پیامک با کاوه‌نگار
        try {
            $apiKey = config('services.kavenegar.api_key') ?: env('KAVENEGAR_API_KEY');

            if (empty($apiKey)) {
                throw new \RuntimeException('KAVENEGAR_API_KEY is not configured.');
            }

            $k = new KavenegarApi($apiKey);
            $k->VerifyLookup($phone, $code, '', '', 'medira-verify', 'sms');
        } catch (\Throwable $e) {
            Cache::forget($cooldownKey);

            Log::error('Kavenegar OTP send failed for medical center manager', [
                'medical_center_id' => $centerId,
                'phone'             => $this->maskPhone($phone),
                'error'             => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'خطا در ارتباط با سرویس پیامک. لطفاً لحظاتی دیگر تلاش کنید.',
            ], 500);
        }

        // ۶. ثبت در جدول otp_codes
        DB::table('otp_codes')->insert([
            'code'       => $code,
            'mobile'     => $phone,
            'created_at' => now(),
        ]);

        // ۷. ذخیره وضعیت OTP در کش
        $otpTtlSeconds = 120;
        $cacheKey      = "medical_center_manager_otp:{$centerId}";

        Cache::put($cacheKey, [
            'phone'         => $phone,
            'national_code' => $nationalCode,
            'code'          => $code,
            'attempts'      => 0,
            'created_at'    => now()->timestamp,
        ], now()->addSeconds($otpTtlSeconds));

        if ($hourlyCount === 0) {
            Cache::put($hourlyLimitKey, 1, now()->addHour());
        } else {
            Cache::increment($hourlyLimitKey);
        }

        $responseData = [
            'expires_in'   => $otpTtlSeconds,
            'retry_after'  => $cooldownSeconds,
            'masked_phone' => $this->maskPhone($phone),
        ];

        if (app()->environment('local') && config('app.debug')) {
            $responseData['debug_otp'] = $code;
        }

        return response()->json([
            'status'           => 200,
            'message'          => 'کد تأیید ۴ رقمی به شماره موبایل مدیر مرکز درمانی ارسال شد.',
            'already_verified' => false,
            'data'             => $responseData,
        ]);
    }

    public function verifyManagerOtpAndShahkar(Request $request)
    {
        $centerId = $this->resolveMedicalCenterId($request);

        $phone        = $this->normalizeIranPhone($request->input('manager_phone'));
        $nationalCode = $this->cleanDigits($request->input('manager_national_code'));
        $otpCode      = $this->cleanDigits($request->input('otp_code'));

        $request->merge([
            'manager_phone'         => $phone,
            'manager_national_code' => $nationalCode,
            'otp_code'              => $otpCode,
        ]);

        $validator = Validator::make($request->all(), [
            'manager_phone'         => ['required', 'string', 'regex:/^09\d{9}$/'],
            'manager_national_code' => ['required', 'string', 'digits:10'],
            'otp_code'              => ['required', 'string', 'digits:4'],
        ], [
            'manager_phone.required'         => 'شماره موبایل مدیر الزامی است.',
            'manager_phone.regex'            => 'فرمت شماره موبایل معتبر نیست.',
            'manager_national_code.required' => 'کد ملی مدیر الزامی است.',
            'manager_national_code.digits'   => 'کد ملی باید دقیقاً ۱۰ رقم باشد.',
            'otp_code.required'              => 'وارد کردن کد تأیید الزامی است.',
            'otp_code.digits'                => 'کد تأیید باید ۴ رقم باشد.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => collect($validator->errors()->all())->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $existingCenter = DB::table('medical_centers_info')
            ->where('user_id', $centerId)
            ->first();

        if ($existingCenter && ($existingCenter->document_status ?? null) === 'approved') {
            return response()->json([
                'status'  => false,
                'message' => 'مدارک شما قبلاً تأیید شده است و امکان تغییر اطلاعات هویتی مدیر وجود ندارد.',
            ], 403);
        }

        $cacheKey = "medical_center_manager_otp:{$centerId}";
        $cached   = Cache::get($cacheKey);

        if (!$cached) {
            return response()->json([
                'status'  => false,
                'message' => 'کد تأیید منقضی شده یا وجود ندارد. لطفاً مجدداً درخواست کد دهید.',
            ], 422);
        }

        if (
            $cached['phone'] !== $phone ||
            $cached['national_code'] !== $nationalCode
        ) {
            return response()->json([
                'status'  => false,
                'message' => 'شماره موبایل یا کد ملی با اطلاعات درخواست کد تأیید مطابقت ندارد.',
            ], 422);
        }

        $maxAttempts = 5;
        if (($cached['attempts'] ?? 0) >= $maxAttempts) {
            Cache::forget($cacheKey);
            return response()->json([
                'status'  => false,
                'message' => 'تعداد تلاش‌های ناموفق بیش از حد مجاز است. لطفاً کد جدید دریافت کنید.',
            ], 429);
        }

        if (!hash_equals((string) $cached['code'], (string) $otpCode)) {
            $cached['attempts'] = ($cached['attempts'] ?? 0) + 1;
            $remainingAttempts  = max(0, $maxAttempts - $cached['attempts']);

            $elapsed      = now()->timestamp - (int) ($cached['created_at'] ?? now()->timestamp);
            $remainingTtl = max(1, 120 - $elapsed);

            if ($remainingAttempts === 0) {
                Cache::forget($cacheKey);
                return response()->json([
                    'status'  => false,
                    'message' => 'تعداد تلاش‌های ناموفق به سقف مجاز رسید. لطفاً کد جدید دریافت کنید.',
                ], 429);
            }

            Cache::put($cacheKey, $cached, now()->addSeconds($remainingTtl));

            return response()->json([
                'status'             => false,
                'message'            => 'کد تأیید واردشده نادرست است.',
                'remaining_attempts' => $remainingAttempts,
            ], 422);
        }

        // استعلام شاهکار (ترتیب: اول موبایل، دوم کد ملی)
        $shahkarResult = FinnotechService::verifyShahkar(
            $cached['phone'],
            $cached['national_code']
        );

        if (!($shahkarResult['success'] ?? false)) {
            return response()->json([
                'status'  => false,
                'message' => $shahkarResult['message'] ?? 'سرویس استعلام هویت موقتاً در دسترس نیست. لطفاً دقایقی دیگر تلاش کنید.',
            ], 503);
        }

        Cache::forget($cacheKey);

        if (!($shahkarResult['isValid'] ?? false)) {
            return response()->json([
                'status'  => false,
                'message' => $shahkarResult['message'] ?? 'شماره موبایل به نام این کد ملی ثبت نشده است.',
                'data'    => [
                    'is_national_code_verified' => false,
                    'track_id'                  => $shahkarResult['trackId'] ?? null,
                ],
            ], 422);
        }

        Cache::forget("medical_center_manager_otp_cooldown:{$centerId}");

        DB::table('medical_centers_info')->updateOrInsert(
            ['user_id' => $centerId],
            [
                'manager_national_code'     => $cached['national_code'],
                'manager_phone'             => $cached['phone'],
                'is_national_code_verified' => 1,
                'updated_at'                => now(),
            ]
        );

        Log::info('MedicalCenter manager Shahkar verified', [
            'medical_center_id' => $centerId,
            'track_id'          => $shahkarResult['trackId'] ?? null,
        ]);

        return response()->json([
            'status'  => 200,
            'message' => 'شماره موبایل و کد ملی مدیر مرکز درمانی با موفقیت از طریق شاهکار تأیید شد.',
            'data'    => [
                'manager_national_code'     => $cached['national_code'],
                'manager_phone'             => $cached['phone'],
                'is_national_code_verified' => true,
                'track_id'                  => $shahkarResult['trackId'] ?? null,
            ],
        ]);
    }

    public function uploadDocuments(Request $request)
    {
        $centerId       = $this->resolveMedicalCenterId($request);
        $existingCenter = DB::table('medical_centers_info')->where('user_id', $centerId)->first();

        // ۱. بررسی پیش‌نیاز احراز هویت مدیر (OTP + شاهکار)
        if (!$existingCenter || !(bool) ($existingCenter->is_national_code_verified ?? false)) {
            return response()->json([
                'status'  => false,
                'message' => 'ابتدا باید شماره موبایل و کد ملی مدیر مرکز درمانی را از طریق کد تأیید و استعلام شاهکار احراز کنید.',
            ], 422);
        }

        if ($request->filled('manager_national_code')) {
            $sentNationalCode = $this->cleanDigits($request->input('manager_national_code'));
            if ($sentNationalCode !== $existingCenter->manager_national_code) {
                return response()->json([
                    'status'  => false,
                    'message' => 'کد ملی ارسال‌شده با کد ملی احرازشده مطابقت ندارد. در صورت تغییر، مجدداً احراز هویت کنید.',
                ], 422);
            }
        }

        if ($request->filled('manager_phone')) {
            $sentPhone = $this->normalizeIranPhone($request->input('manager_phone'));
            if ($sentPhone !== $existingCenter->manager_phone) {
                return response()->json([
                    'status'  => false,
                    'message' => 'شماره موبایل ارسال‌شده با شماره احرازشده مطابقت ندارد. در صورت تغییر، مجدداً احراز هویت کنید.',
                ], 422);
            }
        }

        // ۲. اعتبارسنجی فایل‌ها
        $validator = Validator::make($request->all(), [
            'national_card_image' => [
                Rule::requiredIf(empty($existingCenter->national_card_image)),
                'nullable',
                'file',
                'mimes:jpeg,png,jpg,pdf',
                'max:10240',
            ],
            'business_license_image' => [
                Rule::requiredIf(empty($existingCenter->business_license_image)),
                'nullable',
                'file',
                'mimes:jpeg,png,jpg,pdf',
                'max:10240',
            ],
            'establishment_license_image' => [
                'nullable',
                'file',
                'mimes:jpeg,png,jpg,pdf',
                'max:10240',
            ],
        ], [
            'national_card_image.required' => 'بارگذاری تصویر کارت ملی مدیر الزامی است.',
            'national_card_image.file'     => 'فایل کارت ملی معتبر نیست.',
            'national_card_image.mimes'    => 'فرمت کارت ملی باید jpg، jpeg، png یا pdf باشد.',
            'national_card_image.max'      => 'حجم فایل کارت ملی نباید بیشتر از ۱۰ مگابایت باشد.',
            'national_card_image.uploaded' => 'بارگذاری فایل کارت ملی ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',

            'business_license_image.required' => 'بارگذاری تصویر پروانه بهره‌برداری / مجوز فعالیت مرکز درمانی الزامی است.',
            'business_license_image.file'     => 'فایل مجوز فعالیت معتبر نیست.',
            'business_license_image.mimes'    => 'فرمت مجوز فعالیت باید jpg، jpeg، png یا pdf باشد.',
            'business_license_image.max'      => 'حجم فایل مجوز فعالیت نباید بیشتر از ۱۰ مگابایت باشد.',
            'business_license_image.uploaded' => 'بارگذاری فایل مجوز فعالیت ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',

            'establishment_license_image.file'     => 'فایل پروانه تأسیس معتبر نیست.',
            'establishment_license_image.mimes'    => 'فرمت پروانه تأسیس باید jpg، jpeg، png یا pdf باشد.',
            'establishment_license_image.max'      => 'حجم فایل پروانه تأسیس نباید بیشتر از ۱۰ مگابایت باشد.',
            'establishment_license_image.uploaded' => 'بارگذاری فایل پروانه تأسیس ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => collect($validator->errors()->all())->first() ?? 'اطلاعات ارسالی معتبر نیست.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        // ۳. ذخیره امن فایل‌ها روی دیسک خصوصی local
        $folder = "medical_center_documents/{$centerId}";

        $nationalCardPath = $request->hasFile('national_card_image')
            ? $request->file('national_card_image')->store($folder, 'local')
            : $existingCenter->national_card_image;

        $businessLicensePath = $request->hasFile('business_license_image')
            ? $request->file('business_license_image')->store($folder, 'local')
            : $existingCenter->business_license_image;

        $establishmentLicensePath = $request->hasFile('establishment_license_image')
            ? $request->file('establishment_license_image')->store($folder, 'local')
            : ($existingCenter->establishment_license_image ?? null);

        $data = [
            'national_card_image'       => $nationalCardPath,
            'business_license_image'    => $businessLicensePath,
            'has_uploaded_documents'    => 1,
            'document_status'           => 'pending',
            'document_rejection_reason' => null,
            'updated_at'                => now(),
        ];

        if ($establishmentLicensePath) {
            $data['establishment_license_image'] = $establishmentLicensePath;
        }

        DB::table('medical_centers_info')
            ->where('user_id', $centerId)
            ->update($data);

        return response()->json([
            'status'          => 200,
            'message'         => 'مدارک مرکز درمانی با موفقیت بارگذاری شد و در انتظار بررسی ادمین قرار گرفت.',
            'document_status' => 'pending',
        ]);
    }

    public function downloadDocument(Request $request, $type = null)
    {
        $origin = $request->header('Origin') ?: '*';

        $corsHeaders = [
            'Access-Control-Allow-Origin'      => $origin,
            'Access-Control-Allow-Methods'     => 'GET, OPTIONS',
            'Access-Control-Allow-Headers'     => 'Authorization, Content-Type, Accept, Origin, X-Requested-With',
            'Access-Control-Allow-Credentials' => 'true',
        ];

        if ($request->isMethod('OPTIONS')) {
            return response('', 200, $corsHeaders);
        }

        $type = $type ?? $request->query('type') ?? $request->input('type');

        $allowedTypes = [
            'national_card'         => 'national_card_image',
            'business_license'      => 'business_license_image',
            'establishment_license' => 'establishment_license_image',
        ];

        if (!$type || !array_key_exists($type, $allowedTypes)) {
            return response()->json([
                'status'  => false,
                'message' => 'نوع مدرک نامعتبر یا ارسال نشده است.',
            ], 400, $corsHeaders);
        }

        $column    = $allowedTypes[$type];
        $centerId  = $this->resolveMedicalCenterId($request);
        $docRecord = DB::table('medical_centers_info')->where('user_id', $centerId)->first();

        if (!$docRecord || empty($docRecord->$column)) {
            return response()->json([
                'status'  => false,
                'message' => 'مدرک مورد نظر ثبت نشده است.',
            ], 404, $corsHeaders);
        }

        $filePath = $docRecord->$column;

        if (!Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'status'  => false,
                'message' => 'فایل مدرک در سرور یافت نشد.',
            ], 404, $corsHeaders);
        }

        $mimeType = Storage::disk('local')->mimeType($filePath);
        $fileName = basename($filePath);

        return Storage::disk('local')->response(
            $filePath,
            $fileName,
            array_merge([
                'Content-Type'        => $mimeType,
                'Content-Disposition' => 'inline; filename="' . $fileName . '"',
            ], $corsHeaders)
        );
    }

    // =========================================================================
    // توابع کمکی (Helpers)
    // =========================================================================

    private function resolveMedicalCenterId(Request $request): int
    {
        return (int) ($request->input('medical_center_id') ?? $request->user()?->id ?? auth()->id());
    }

    private function cleanDigits(?string $str): ?string
    {
        if ($str === null) {
            return null;
        }

        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $english = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        return trim(str_replace($arabic, $english, str_replace($persian, $english, $str)));
    }

    private function isValidIranianNationalCode(string $code): bool
    {
        if (!preg_match('/^\d{10}$/', $code) || preg_match('/^(\d)\1{9}$/', $code)) {
            return false;
        }

        $check = (int) $code[9];
        $sum   = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $code[$i] * (10 - $i);
        }

        $remainder = $sum % 11;

        return ($remainder < 2 && $check === $remainder)
            || ($remainder >= 2 && $check === (11 - $remainder));
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) {
            return $phone;
        }

        return substr($phone, 0, 4) . '***' . substr($phone, -4);
    }

    private function normalizeIranPhone(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        $phone          = $this->cleanDigits($value);
        $cleaned        = preg_replace('/[\p{Cf}\s]+/u', '', $phone) ?? '';
        $hasLeadingPlus = str_starts_with($cleaned, '+');
        $digitsOnly     = preg_replace('/\D+/', '', $cleaned) ?? '';

        if ($digitsOnly === '') {
            return '';
        }

        if (str_starts_with($digitsOnly, '0098')) {
            $rest = substr($digitsOnly, 4);
            if (str_starts_with($rest, '09') && strlen($rest) === 11) {
                return $rest;
            }
            if (str_starts_with($rest, '9') && strlen($rest) === 10) {
                return '0' . $rest;
            }
        }

        if (str_starts_with($digitsOnly, '98')) {
            $rest = substr($digitsOnly, 2);
            if (str_starts_with($rest, '09') && strlen($rest) === 11) {
                return $rest;
            }
            if (str_starts_with($rest, '9') && strlen($rest) === 10) {
                return '0' . $rest;
            }
        }

        if (!$hasLeadingPlus && str_starts_with($digitsOnly, '9') && strlen($digitsOnly) === 10) {
            return '0' . $digitsOnly;
        }

        return $hasLeadingPlus ? ('+' . $digitsOnly) : $digitsOnly;
    }
}
