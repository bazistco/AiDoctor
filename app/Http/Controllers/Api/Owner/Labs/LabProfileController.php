<?php

namespace App\Http\Controllers\Api\Owner\Labs;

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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Kavenegar\KavenegarApi;

class LabProfileController extends Controller
{
    use ApiResponse;

    /**
     * کد بابت حق اشتراک آزمایشگاه در جدول orders
     * (در کلینیک زیبایی 11 بود؛ این عدد را با کالبک پرداخت pg/call_back هماهنگ کنید)
     */
    private const LAB_SUBSCRIPTION_REASON_ID = 12;

    public function finance(Request $request)
    {
        $userId = auth()->id();
        $period = $request->input('period', 'month');
        $wallet = DB::table('wallets')->where('user_id', $userId)->first();
        $query  = DB::table('wallet_transactions')->where('wallet_id', $wallet->id);

        // فیلتر زمانی
        $now = Carbon::now();
        if ($period === 'day') {
            $query->whereDate('created_at', $now->toDateString());
        } elseif ($period === 'week') {
            $query->where('created_at', '>=', $now->subDays(7));
        } elseif ($period === 'month') {
            $query->where('created_at', '>=', $now->subDays(30));
        }

        $transactions = $query->orderBy('created_at', 'desc')->get();

        // محاسبه مجموع واریزی‌ها (type = 1)
        $totalIncome = $transactions->where('type', 1)->sum('amount');

        // فرمت کردن داده‌ها برای فرانت‌اند
        $rows = $transactions->map(function ($trx) {
            return [
                'id'          => $trx->id,
                'code'        => 'TRX-' . $trx->id,
                'amount'      => (float) $trx->amount/10,
                'type'        => (int) $trx->type, // 1: واریز, 2: برداشت
                'description' => $trx->description ?? 'تراکنش سیستمی',
                'date'        => Carbon::parse($trx->created_at)->format('Y-m-d H:i:s'),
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
        $labId = $this->resolveLabId($request);

        $lab = DB::table('labs_info')
            ->where('user_id', $labId)
            ->first();

        if (!$lab) {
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

        $data = (array) $lab;
        $data['image_url'] = $toStorageUrl($lab->image ?? null);

        // وضعیت اشتراک (برای SubscriptionGuard)
        $data['has_paid_subscription'] = (bool) ($lab->has_paid_subscription ?? false);
        $data['subscription_paid_at']  = $lab->subscription_paid_at ?? null;

        // وضعیت مدارک و احراز هویت (برای DocumentsGuard)
        $data['has_uploaded_documents']    = (bool) ($lab->has_uploaded_documents ?? false);
        $data['document_status']           = $lab->document_status ?? 'not_uploaded';
        $data['document_rejection_reason'] = $lab->document_rejection_reason ?? null;

        // اطلاعات مدیر و وضعیت شاهکار
        $data['manager_national_code']     = $lab->manager_national_code ?? null;
        $data['manager_phone']             = $lab->manager_phone ?? null;
        $data['is_national_code_verified'] = (bool) ($lab->is_national_code_verified ?? false);

        $data['national_card_image']         = $toStorageUrl($lab->national_card_image ?? null);
        $data['business_license_image']      = $toStorageUrl($lab->business_license_image ?? null);
        $data['establishment_license_image'] = $toStorageUrl($lab->establishment_license_image ?? null);

        $data['documents'] = [
            'national_card'         => $data['national_card_image'],
            'business_license'      => $data['business_license_image'],
            'establishment_license' => $data['establishment_license_image'],
        ];

        return $this->success($data);
    }

    public function toggleStatus(Request $request)
    {
        $userId = auth()->id();
        if (!$userId) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $lab = DB::table('labs_info')->where('user_id', $userId)->first();

        if (!$lab) {
            return response()->json(['message' => 'آزمایشگاه یافت نشد'], 404);
        }

        $newStatus = $lab->status == 1 ? 0 : 1;

        DB::table('labs_info')
            ->where('user_id', $userId)
            ->update(['status' => $newStatus]);

        return response()->json([
            'status'   => $newStatus,
            'message'  => 'وضعیت با موفقیت تغییر کرد',
            'isActive' => (bool) $newStatus,
        ]);
    }

    public function update(Request $request)
    {
        $labId = $this->resolveLabId($request);

        $validator = Validator::make($request->all(), [
            'name'                 => 'sometimes|required|string|max:255',
            'license_number'       => 'nullable|string|max:255',
            'technical_manager'    => 'nullable|string|max:255',
            'work_hours'           => 'nullable|string|max:255',
            'address'              => 'nullable|string',
            'status'               => 'nullable|integer|in:0,1',
            'min_order_amount'     => 'nullable|integer|min:0',
            'home_acceptance'      => 'sometimes|boolean',
            'in_person_acceptance' => 'sometimes|boolean',
            'image'                => 'sometimes|nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'lat'                  => 'nullable|numeric',
            'lng'                  => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return $this->error(
                'داده‌های ورودی نامعتبر است',
                422,
                $validator->errors()
            );
        }

        $lab = DB::table('labs_info')
            ->where('user_id', $labId)
            ->first();

        if (!$lab) {
            return response()->json([
                'status'  => false,
                'message' => 'آزمایشگاه یافت نشد',
            ], 404);
        }

        $data = $validator->validated();
        unset($data['image']);

        if ($request->hasFile('image')) {
            if (!empty($lab->image)) {
                Storage::disk('public')->delete($lab->image);
            }

            $data['image'] = $request->file('image')->store('labs', 'public');
        }

        DB::table('labs_info')
            ->where('user_id', $labId)
            ->update($data);

        return $this->success(null, 'پروفایل آزمایشگاه بروزرسانی شد');
    }

    // =========================================================================
    // اشتراک آزمایشگاه
    // =========================================================================

    public function paySubscriptionFee(Request $request, OrderService $orderService, PaymentService $paymentService)
    {
        $labId = $this->resolveLabId($request);

        if (!$labId) {
            return response()->json([
                'success' => false,
                'message' => 'شناسه آزمایشگاه یافت نشد.',
            ], 404);
        }

        $lab = DB::table('labs_info')
            ->where('user_id', $labId)
            ->first();

        if (!$lab) {
            return response()->json([
                'success' => false,
                'message' => 'ابتدا اطلاعات پروفایل آزمایشگاه را تکمیل کنید.',
            ], 404);
        }

        if ((bool) ($lab->has_paid_subscription ?? false)) {
            return response()->json([
                'success' => false,
                'message' => 'شما قبلاً حق اشتراک آزمایشگاه را پرداخت کرده‌اید.',
            ], 400);
        }

        // مبلغ حق اشتراک (در محیط تست 15000، برای پروداکشن مبلغ نهایی را جایگزین کنید)
        $feeAmount = 14990000;

        DB::beginTransaction();
        try {
            $orderResult = $orderService->createOrReuse(
                userId:      $labId,
                reasonId:    self::LAB_SUBSCRIPTION_REASON_ID,
                reasonRef:   $labId,
                amount:      $feeAmount,
                description: 'حق اشتراک عضویت آزمایشگاه'
            );

            $callbackUrl = 'https://mediraai.com/api/pg/call_back';

            $paymentResult = $paymentService->initiate(
                orderId:     $orderResult['order_id'],
                userId:      $labId,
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
            Log::error('Lab paySubscriptionFee error', [
                'lab_id' => $labId,
                'error'  => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'خطا در ایجاد سفارش پرداخت اشتراک.',
            ], 500);
        }
    }

    // =========================================================================
    // مدارک و احراز هویت مدیر آزمایشگاه (OTP + شاهکار)
    // =========================================================================

    public function getDocumentsStatus(Request $request)
    {
        $labId = $this->resolveLabId($request);
        $lab   = DB::table('labs_info')->where('user_id', $labId)->first();

        if (!$lab) {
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
                    ? secure_url('/api/owner/lab/documents/download?type=' . $type)
                    : null,
            ];
        };

        return response()->json([
            'status'                    => $lab->document_status ?? 'not_uploaded',
            'manager_national_code'     => $lab->manager_national_code ?? null,
            'manager_phone'             => $lab->manager_phone ?? null,
            'is_national_code_verified' => (bool) ($lab->is_national_code_verified ?? false),
            'rejection_reason'          => $lab->document_rejection_reason ?? null,
            'documents'                 => [
                'national_card'         => $makeDocMeta($lab->national_card_image ?? null, 'national_card'),
                'business_license'      => $makeDocMeta($lab->business_license_image ?? null, 'business_license'),
                'establishment_license' => $makeDocMeta($lab->establishment_license_image ?? null, 'establishment_license'),
            ],
        ]);
    }

    public function sendManagerOtp(Request $request)
    {
        $labId = $this->resolveLabId($request);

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
            'manager_phone.required'         => 'وارد کردن شماره موبایل مدیر آزمایشگاه الزامی است.',
            'manager_phone.regex'            => 'فرمت شماره موبایل معتبر نیست (مثال: 09123456789).',
            'manager_national_code.required' => 'وارد کردن کد ملی مدیر آزمایشگاه الزامی است.',
            'manager_national_code.digits'   => 'کد ملی باید دقیقاً ۱۰ رقم باشد.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => collect($validator->errors()->all())->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // ۱. بررسی وضعیت فعلی آزمایشگاه
        $existingLab = DB::table('labs_info')
            ->where('user_id', $labId)
            ->first();

        if ($existingLab && ($existingLab->document_status ?? null) === 'approved') {
            return response()->json([
                'status'  => false,
                'message' => 'مدارک شما قبلاً تأیید شده است و امکان تغییر اطلاعات هویتی مدیر وجود ندارد.',
            ], 403);
        }

        if (
            $existingLab &&
            (bool) ($existingLab->is_national_code_verified ?? false) &&
            $existingLab->manager_phone === $phone &&
            $existingLab->manager_national_code === $nationalCode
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
        $hourlyLimitKey = "lab_manager_otp_hourly:{$labId}";
        $hourlyCount    = (int) Cache::get($hourlyLimitKey, 0);

        if ($hourlyCount >= 10) {
            return response()->json([
                'status'  => false,
                'message' => 'تعداد درخواست‌های کد تأیید شما در یک ساعت گذشته به سقف مجاز رسیده است. لطفاً ساعتی دیگر تلاش کنید.',
            ], 429);
        }

        // ۳. قفل اتمیک Cooldown (۱۲۰ ثانیه)
        $cooldownSeconds = 120;
        $cooldownKey     = "lab_manager_otp_cooldown:{$labId}";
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

            Log::error('Kavenegar OTP send failed for lab manager', [
                'lab_id' => $labId,
                'phone'  => $this->maskPhone($phone),
                'error'  => $e->getMessage(),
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
        $cacheKey      = "lab_manager_otp:{$labId}";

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
            'message'          => 'کد تأیید ۴ رقمی به شماره موبایل مدیر آزمایشگاه ارسال شد.',
            'already_verified' => false,
            'data'             => $responseData,
        ]);
    }

    public function verifyManagerOtpAndShahkar(Request $request)
    {
        $labId = $this->resolveLabId($request);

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

        $existingLab = DB::table('labs_info')
            ->where('user_id', $labId)
            ->first();

        if ($existingLab && ($existingLab->document_status ?? null) === 'approved') {
            return response()->json([
                'status'  => false,
                'message' => 'مدارک شما قبلاً تأیید شده است و امکان تغییر اطلاعات هویتی مدیر وجود ندارد.',
            ], 403);
        }

        $cacheKey = "lab_manager_otp:{$labId}";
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

        Cache::forget("lab_manager_otp_cooldown:{$labId}");

        DB::table('labs_info')->updateOrInsert(
            ['user_id' => $labId],
            [
                'manager_national_code'     => $cached['national_code'],
                'manager_phone'             => $cached['phone'],
                'is_national_code_verified' => 1,
                'updated_at'                => now(),
            ]
        );

        Log::info('Lab manager Shahkar verified', [
            'lab_id'   => $labId,
            'track_id' => $shahkarResult['trackId'] ?? null,
        ]);

        return response()->json([
            'status'  => 200,
            'message' => 'شماره موبایل و کد ملی مدیر آزمایشگاه با موفقیت از طریق شاهکار تأیید شد.',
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
        $labId       = $this->resolveLabId($request);
        $existingLab = DB::table('labs_info')->where('user_id', $labId)->first();

        // ۱. بررسی پیش‌نیاز احراز هویت مدیر (OTP + شاهکار)
        if (!$existingLab || !(bool) ($existingLab->is_national_code_verified ?? false)) {
            return response()->json([
                'status'  => false,
                'message' => 'ابتدا باید شماره موبایل و کد ملی مدیر آزمایشگاه را از طریق کد تأیید و استعلام شاهکار احراز کنید.',
            ], 422);
        }

        if ($request->filled('manager_national_code')) {
            $sentNationalCode = $this->cleanDigits($request->input('manager_national_code'));
            if ($sentNationalCode !== $existingLab->manager_national_code) {
                return response()->json([
                    'status'  => false,
                    'message' => 'کد ملی ارسال‌شده با کد ملی احرازشده مطابقت ندارد. در صورت تغییر، مجدداً احراز هویت کنید.',
                ], 422);
            }
        }

        if ($request->filled('manager_phone')) {
            $sentPhone = $this->normalizeIranPhone($request->input('manager_phone'));
            if ($sentPhone !== $existingLab->manager_phone) {
                return response()->json([
                    'status'  => false,
                    'message' => 'شماره موبایل ارسال‌شده با شماره احرازشده مطابقت ندارد. در صورت تغییر، مجدداً احراز هویت کنید.',
                ], 422);
            }
        }

        // ۲. اعتبارسنجی فایل‌ها
        $validator = Validator::make($request->all(), [
            'national_card_image' => [
                Rule::requiredIf(empty($existingLab->national_card_image)),
                'nullable',
                'file',
                'mimes:jpeg,png,jpg,pdf',
                'max:10240',
            ],
            'business_license_image' => [
                Rule::requiredIf(empty($existingLab->business_license_image)),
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

            'business_license_image.required' => 'بارگذاری تصویر پروانه بهره‌برداری / مجوز فعالیت آزمایشگاه الزامی است.',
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
        $folder = "lab_documents/{$labId}";

        $nationalCardPath = $request->hasFile('national_card_image')
            ? $request->file('national_card_image')->store($folder, 'local')
            : $existingLab->national_card_image;

        $businessLicensePath = $request->hasFile('business_license_image')
            ? $request->file('business_license_image')->store($folder, 'local')
            : $existingLab->business_license_image;

        $establishmentLicensePath = $request->hasFile('establishment_license_image')
            ? $request->file('establishment_license_image')->store($folder, 'local')
            : ($existingLab->establishment_license_image ?? null);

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

        DB::table('labs_info')
            ->where('user_id', $labId)
            ->update($data);

        return response()->json([
            'status'          => 200,
            'message'         => 'مدارک آزمایشگاه با موفقیت بارگذاری شد و در انتظار بررسی ادمین قرار گرفت.',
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
        $labId     = $this->resolveLabId($request);
        $docRecord = DB::table('labs_info')->where('user_id', $labId)->first();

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

    private function resolveLabId(Request $request): int
    {
        return (int) ($request->input('lab_id') ?? $request->user()?->id ?? auth()->id());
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
