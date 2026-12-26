<?php

namespace App\Http\Controllers\Api\Owner\Beauty;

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

class BeautyProfileController extends \App\Http\Controllers\Controller
{

    use ApiResponse;

    public function update(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'name'        => 'required|string|max:255',
            'phone'       => 'nullable|string|max:30',
            'address'     => 'nullable|string|max:1000',
            'work_hours'  => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
            'lat'         => 'nullable|numeric',
            'lng'         => 'nullable|numeric',
            'status'      => 'nullable|integer|in:0,1',
            'image'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $clinicId = (int) ($request->input('beauty_clinic_id') ?? auth()->id());

        if (!$clinicId) {
            return response()->json([
                'status'  => false,
                'message' => 'شناسه کلینیک زیبایی یافت نشد.',
            ], 404);
        }

        $existing = DB::table('beauty_clinic_info')
            ->where('user_id', $clinicId)
            ->first();

        $imagePath        = $existing->image ?? null;
        $isAvatarVerified = (int) ($existing->is_avatar_verified ?? 0);

        if ($request->hasFile('image')) {
            $imagePath        = $request->file('image')->store('beauty_clinics', 'public');
            $isAvatarVerified = 0; // هنگام آپلود عکس جدید، در انتظار تایید قرار می‌گیرد
        }

        $payload = [
            'name'               => trim($request->input('name')),
            'phone'              => $request->input('phone', $existing->phone ?? null),
            'address'            => $request->input('address', $existing->address ?? null),
            'work_hours'         => $request->input('work_hours', $existing->work_hours ?? null),
            'description'        => $request->input('description', $existing->description ?? null),
            'lat'                => $request->input('lat', $existing->lat ?? null),
            'lng'                => $request->input('lng', $existing->lng ?? null),
            'image'              => $imagePath,
            'is_avatar_verified' => $isAvatarVerified,
            'status'             => $request->has('status')
                ? (int) $request->input('status')
                : (int) ($existing->status ?? 1),
            'updated_at'         => now(),
        ];

        DB::transaction(function () use ($clinicId, $existing, $payload) {
            $infoData = $payload;
            unset($infoData['name']); // نام در جدول users ذخیره می‌شود

            if ($existing) {
                DB::table('beauty_clinic_info')
                    ->where('user_id', $clinicId)
                    ->update($infoData);
            } else {
                $slugBase = \Illuminate\Support\Str::slug($payload['name']) ?: 'beauty-clinic';
                $infoData['user_id']    = $clinicId;
                $infoData['slug']       = "{$slugBase}-{$clinicId}";
                $infoData['created_at'] = now();

                DB::table('beauty_clinic_info')->insert($infoData);
            }

            DB::table('users')
                ->where('id', $clinicId)
                ->update([
                    'name'       => $payload['name'],
                    'updated_at' => now(),
                ]);
        });

        $defaultImageUrl = 'https://api.mediraai.com/clinic.jpg';
        $uploadedImageUrl = !empty($imagePath)
            ? (str_starts_with($imagePath, 'http')
                ? $imagePath
                : 'https://api.mediraai.com/storage/' . ltrim($imagePath, '/'))
            : null;

        $publicImageUrl = ($isAvatarVerified === 1 && $uploadedImageUrl)
            ? $uploadedImageUrl
            : $defaultImageUrl;

        return $this->success(array_merge($payload, [
            'user_id'            => $clinicId,
            'image_url'          => $publicImageUrl,   // خروجی عمومی برای نمایش در سایت (با در نظر گرفتن تایید)
            'raw_image_url'      => $uploadedImageUrl,  // تصویر واقعی آپلودشده برای پنل مدیریت خود کلینیک/ادمین
            'default_image_url'  => $defaultImageUrl,
        ]), 'پروفایل کلینیک زیبایی با موفقیت بروزرسانی شد.');
    }

    public function show(Request $request)
    {
        $beautyClinicId = (int) ($request->input('beauty_clinic_id') ?? auth()->id());

        $clinic = DB::table('beauty_clinic_info')
            ->where('user_id', $beautyClinicId)
            ->first();

        if (!$clinic) {
            return $this->success(null);
        }

        $user = DB::table('users')
            ->where('id', $beautyClinicId)
            ->first();

        $toStorageUrl = function (?string $path): ?string {
            if (empty($path)) {
                return null;
            }
            return str_starts_with($path, 'http')
                ? $path
                : 'https://api.mediraai.com/storage/' . ltrim($path, '/');
        };

        $defaultImageUrl  = 'https://api.mediraai.com/clinic.jpg';
        $uploadedImageUrl = $toStorageUrl($clinic->image ?? null);
        $isVerified       = (int) ($clinic->is_avatar_verified ?? 0) === 1;

        $data = (array) $clinic;

        // اطلاعات پایه و تصویر پروفایل
        $data['name']               = $user?->name ?? '';
        $data['is_avatar_verified'] = (int) ($clinic->is_avatar_verified ?? 0);
        $data['image_url']          = ($isVerified && $uploadedImageUrl)
            ? $uploadedImageUrl
            : $defaultImageUrl;
        $data['raw_image_url']      = $uploadedImageUrl;

        // وضعیت اشتراک (برای SubscriptionGuard)
        $data['has_paid_subscription'] = (bool) ($clinic->has_paid_subscription ?? false);
        $data['subscription_paid_at']  = $clinic->subscription_paid_at ?? null;

        // وضعیت مدارک و احراز هویت (برای DocumentsGuard)
        $data['has_uploaded_documents']    = (bool) ($clinic->has_uploaded_documents ?? false);
        $data['document_status']           = $clinic->document_status ?? 'not_uploaded';
        $data['document_rejection_reason'] = $clinic->document_rejection_reason ?? null;

        // اطلاعات مدیر و لینک کامل مدارک
        $data['manager_national_code']    = $clinic->manager_national_code ?? null;
        $data['manager_phone']            = $clinic->manager_phone ?? null;
        $data['is_national_code_verified'] = (bool) ($clinic->is_national_code_verified ?? false);

        $data['national_card_image']         = $toStorageUrl($clinic->national_card_image ?? null);
        $data['business_license_image']      = $toStorageUrl($clinic->business_license_image ?? null);
        $data['establishment_license_image'] = $toStorageUrl($clinic->establishment_license_image ?? null);

        $data['documents'] = [
            'national_card'         => $data['national_card_image'],
            'business_license'      => $data['business_license_image'],
            'establishment_license' => $data['establishment_license_image'],
        ];

        return $this->success($data);
    }
    public function finance(Request $request)
    {
        $userId = auth()->id();
        $period = $request->input('period', 'month');
        $wallet=DB::table('wallets')->where('user_id',$userId)->first();
        $query = DB::table('wallet_transactions')
            ->leftJoin('orders', function ($join) {
                $join->on('wallet_transactions.subject_id', '=', 'orders.id')->where('wallet_transactions.type', '=', 1)
                    ->where('wallet_transactions.subject_type', '=', 2)
                    ->where('orders.reason_id', '=', 10);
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
                'date'        => \Carbon\Carbon::parse($trx->created_at)->format('Y-m-d H:i:s'),
                'reason_ref'  => $trx->reason_ref ?? null,
            ];
        })->values();


        return response()->json([
            'status' => 200,
            'data' => [
                'balance' => $wallet->balance,
                'totalIncome' => $totalIncome,
                'rows' => $rows
            ]
        ]);
    }
    public function paySubscriptionFee(Request $request, OrderService $orderService, PaymentService $paymentService)
    {
        $clinicId = (int) ($request->input('beauty_clinic_id') ?? auth()->id());

        if (!$clinicId) {
            return response()->json([
                'success' => false,
                'message' => 'شناسه کلینیک زیبایی یافت نشد.',
            ], 404);
        }

        $clinic = DB::table('beauty_clinic_info')
            ->where('user_id', $clinicId)
            ->first();

        if (!$clinic) {
            return response()->json([
                'success' => false,
                'message' => 'ابتدا اطلاعات پروفایل کلینیک زیبایی را تکمیل کنید.',
            ], 404);
        }

        // بررسی اینکه آیا از قبل حق اشتراک را پرداخت کرده است یا خیر
        if ((bool) ($clinic->has_paid_subscription ?? false)) {
            return response()->json([
                'success' => false,
                'message' => 'شما قبلاً حق اشتراک کلینیک زیبایی را پرداخت کرده‌اید.',
            ], 400);
        }

        // مبلغ حق اشتراک (در محیط تست 15000، برای پروداکشن مبلغ نهایی را جایگزین کنید)
        $feeAmount = 15000;
        $feeAmount = 14990000;

        DB::beginTransaction();
        try {
            // ایجاد سفارش با کد بابت 11 (حق اشتراک کلینیک زیبایی) و reason_ref = $clinicId
            $orderResult = $orderService->createOrReuse(
                userId:      $clinicId,
                reasonId:    11,
                reasonRef:   $clinicId,
                amount:      $feeAmount,
                description: 'حق اشتراک عضویت کلینیک زیبایی'
            );

            $callbackUrl = 'https://mediraai.com/api/pg/call_back';

            $paymentResult = $paymentService->initiate(
                orderId:     $orderResult['order_id'],
                userId:      $clinicId,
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
            Log::error('BeautyClinic paySubscriptionFee error', [
                'clinic_id' => $clinicId,
                'error'     => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'خطا در ایجاد سفارش پرداخت اشتراک.',
            ], 500);
        }
    }

    private function resolveClinicId(Request $request): int
    {
        return (int) ($request->input('beauty_clinic_id') ?? $request->user()?->id ?? auth()->id());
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

    /**
     * اعتبارسنجی الگوریتم رسمی کد ملی ایران (رقم کنترلی)
     */
    private function isValidNationalCode(string $code): bool
    {
        if (!preg_match('/^\d{10}$/', $code) || preg_match('/^(\d)\1{9}$/', $code)) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $code[$i]) * (10 - $i);
        }

        $remainder = $sum % 11;
        $checkDigit = (int) $code[9];

        return ($remainder < 2 && $checkDigit === $remainder)
            || ($remainder >= 2 && $checkDigit === (11 - $remainder));
    }
    public function getDocumentsStatus(Request $request)
    {
        $clinicId = $this->resolveClinicId($request);
        $clinic = DB::table('beauty_clinic_info')->where('user_id', $clinicId)->first();

        if (!$clinic) {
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
            if (!$path) return null;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            return in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) ? 'image' : 'pdf';
        };

        $makeDocMeta = function (?string $path, string $type) use ($getFileType) {
            return [
                'exists'       => !empty($path),
                'type'         => $getFileType($path),
                'download_url' => !empty($path)
                    ? secure_url('/api/owner/beauty-clinic/documents/download?type=' . $type)
                    : null,
            ];
        };

        return response()->json([
            'status'                    => $clinic->document_status ?? 'not_uploaded',
            'manager_national_code'     => $clinic->manager_national_code ?? null,
            'manager_phone'             => $clinic->manager_phone ?? null,
            'is_national_code_verified' => (bool) ($clinic->is_national_code_verified ?? false),
            'rejection_reason'          => $clinic->document_rejection_reason ?? null,
            'documents'                 => [
                'national_card'         => $makeDocMeta($clinic->national_card_image ?? null, 'national_card'),
                'business_license'      => $makeDocMeta($clinic->business_license_image ?? null, 'business_license'),
                'establishment_license' => $makeDocMeta($clinic->establishment_license_image ?? null, 'establishment_license'),
            ],
        ]);
    }
    public function uploadDocuments(Request $request)
    {
        $clinicId = $this->resolveClinicId($request);
        $existingClinic = DB::table('beauty_clinic_info')->where('user_id', $clinicId)->first();

        // 1. بررسی پیش‌نیاز احراز هویت مدیر (OTP + شاهکار)
        if (!$existingClinic || !(bool) ($existingClinic->is_national_code_verified ?? false)) {
            return response()->json([
                'status'  => false,
                'message' => 'ابتدا باید شماره موبایل و کد ملی مدیر کلینیک را از طریق کد تأیید و استعلام شاهکار احراز کنید.',
            ], 422);
        }

        // اگر فرانت شماره یا کد ملی را همراه فرم فرستاد، باید دقیقاً همان مقادیر احرازشده باشد
        if ($request->filled('manager_national_code')) {
            $sentNationalCode = $this->cleanDigits($request->input('manager_national_code'));
            if ($sentNationalCode !== $existingClinic->manager_national_code) {
                return response()->json([
                    'status'  => false,
                    'message' => 'کد ملی ارسال‌شده با کد ملی احرازشده مطابقت ندارد. در صورت تغییر، مجدداً احراز هویت کنید.',
                ], 422);
            }
        }

        if ($request->filled('manager_phone')) {
            $sentPhone = $this->cleanDigits($request->input('manager_phone'));
            if ($sentPhone !== $existingClinic->manager_phone) {
                return response()->json([
                    'status'  => false,
                    'message' => 'شماره موبایل ارسال‌شده با شماره احرازشده مطابقت ندارد. در صورت تغییر، مجدداً احراز هویت کنید.',
                ], 422);
            }
        }

        // 2. اعتبارسنجی فایل‌ها
        $validator = Validator::make($request->all(), [
            'national_card_image' => [
                Rule::requiredIf(empty($existingClinic->national_card_image)),
                'nullable',
                'file',
                'mimes:jpeg,png,jpg,pdf',
                'max:10240',
            ],
            'business_license_image' => [
                Rule::requiredIf(empty($existingClinic->business_license_image)),
                'nullable',
                'file',
                'mimes:jpeg,png,jpg,pdf',
                'max:10240',
            ],
            // اختیاری (مشابه پروانه مطب پزشک)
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

            'business_license_image.required' => 'بارگذاری تصویر پروانه کسب / مجوز فعالیت الزامی است.',
            'business_license_image.file'     => 'فایل پروانه کسب معتبر نیست.',
            'business_license_image.mimes'    => 'فرمت پروانه کسب باید jpg، jpeg، png یا pdf باشد.',
            'business_license_image.max'      => 'حجم فایل پروانه کسب نباید بیشتر از ۱۰ مگابایت باشد.',
            'business_license_image.uploaded' => 'بارگذاری فایل پروانه کسب ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',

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

        // 3. ذخیره امن فایل‌ها روی دیسک خصوصی local
        $folder = "beauty_clinic_documents/{$clinicId}";

        $nationalCardPath = $request->hasFile('national_card_image')
            ? $request->file('national_card_image')->store($folder, 'local')
            : $existingClinic->national_card_image;

        $businessLicensePath = $request->hasFile('business_license_image')
            ? $request->file('business_license_image')->store($folder, 'local')
            : $existingClinic->business_license_image;

        $establishmentLicensePath = $request->hasFile('establishment_license_image')
            ? $request->file('establishment_license_image')->store($folder, 'local')
            : ($existingClinic->establishment_license_image ?? null);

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

        DB::table('beauty_clinic_info')
            ->where('user_id', $clinicId)
            ->update($data);

        return response()->json([
            'status'          => 200,
            'message'         => 'مدارک کلینیک زیبایی با موفقیت بارگذاری شد و در انتظار بررسی ادمین قرار گرفت.',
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

        $column = $allowedTypes[$type];
        $clinicId = $this->resolveClinicId($request);
        $docRecord = DB::table('beauty_clinic_info')->where('user_id', $clinicId)->first();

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
    public function verifyManagerOtpAndShahkar(Request $request)
    {
        $clinicId = $this->resolveClinicId($request);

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

        // جلوگیری از تغییر اطلاعات هویتی پس از تأیید نهایی مدارک توسط ادمین
        $existingClinic = DB::table('beauty_clinic_info')
            ->where('user_id', $clinicId)
            ->first();

        if ($existingClinic && ($existingClinic->document_status ?? null) === 'approved') {
            return response()->json([
                'status'  => false,
                'message' => 'مدارک شما قبلاً تأیید شده است و امکان تغییر اطلاعات هویتی مدیر وجود ندارد.',
            ], 403);
        }

        $cacheKey = "beauty_manager_otp:{$clinicId}";
        $cached   = Cache::get($cacheKey);

        if (!$cached) {
            return response()->json([
                'status'  => false,
                'message' => 'کد تأیید منقضی شده یا وجود ندارد. لطفاً مجدداً درخواست کد دهید.',
            ], 422);
        }

        // جلوگیری از دستکاری شماره یا کد ملی بین مرحله ارسال و تأیید
        if (
            $cached['phone'] !== $phone ||
            $cached['national_code'] !== $nationalCode
        ) {
            return response()->json([
                'status'  => false,
                'message' => 'شماره موبایل یا کد ملی با اطلاعات درخواست کد تأیید مطابقت ندارد.',
            ], 422);
        }

        // محدودیت دفعات تلاش اشتباه (جلوگیری از Brute-force)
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

            // محاسبه زمان باقی‌مانده واقعی OTP تا با تلاش اشتباه، انقضا تمدید نشود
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

        // استعلام تطابق شماره موبایل و کد ملی از طریق فینوتک (ترتیب: اول موبایل، دوم کد ملی)
        $shahkarResult = FinnotechService::verifyShahkar(
            $cached['phone'],
            $cached['national_code']
        );

        // در صورت خطای فنی یا قطعی فینوتک، OTP را پاک نمی‌کنیم تا کاربر بدون ارسال مجدد پیامک بتواند دوباره تلاش کند
        if (!($shahkarResult['success'] ?? false)) {
            return response()->json([
                'status'  => false,
                'message' => $shahkarResult['message'] ?? 'سرویس استعلام هویت موقتاً در دسترس نیست. لطفاً دقایقی دیگر تلاش کنید.',
            ], 503);
        }

        // پس از دریافت پاسخ قطعی از شاهکار، OTP مصرف می‌شود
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

        // آزاد کردن Cooldown پس از موفقیت کامل
        Cache::forget("beauty_manager_otp_cooldown:{$clinicId}");

        // ثبت وضعیت احراز هویت موفق در دیتابیس
        DB::table('beauty_clinic_info')->updateOrInsert(
            ['user_id' => $clinicId],
            [
                'manager_national_code'     => $cached['national_code'],
                'manager_phone'             => $cached['phone'],
                'is_national_code_verified' => 1,
                'updated_at'                => now(),
            ]
        );

        Log::info('Beauty clinic manager Shahkar verified', [
            'clinic_id' => $clinicId,
            'track_id'  => $shahkarResult['trackId'] ?? null,
        ]);

        return response()->json([
            'status'  => 200,
            'message' => 'شماره موبایل و کد ملی مدیر کلینیک با موفقیت از طریق شاهکار تأیید شد.',
            'data'    => [
                'manager_national_code'     => $cached['national_code'],
                'manager_phone'             => $cached['phone'],
                'is_national_code_verified' => true,
                'track_id'                  => $shahkarResult['trackId'] ?? null,
            ],
        ]);
    }

    public function sendManagerOtp(Request $request)
    {
        $clinicId = $this->resolveClinicId($request);

        $phone        = $this->cleanDigits($request->input('manager_phone'));
        $nationalCode = $this->cleanDigits($request->input('manager_national_code'));

        // نرمال‌سازی پیش‌شماره ایران (+98، 0098، 98 -> 09)
        if (str_starts_with($phone, '+98')) {
            $phone = '0' . substr($phone, 3);
        } elseif (str_starts_with($phone, '0098')) {
            $phone = '0' . substr($phone, 4);
        } elseif (str_starts_with($phone, '98') && strlen($phone) === 12) {
            $phone = '0' . substr($phone, 2);
        }

        $request->merge([
            'manager_phone'         => $phone,
            'manager_national_code' => $nationalCode,
        ]);

        $validator = Validator::make($request->all(), [
            'manager_phone' => ['required', 'string', 'regex:/^09\d{9}$/'],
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
            'manager_phone.required'         => 'وارد کردن شماره موبایل مدیر کلینیک الزامی است.',
            'manager_phone.regex'            => 'فرمت شماره موبایل معتبر نیست (مثال: 09123456789).',
            'manager_national_code.required' => 'وارد کردن کد ملی مدیر کلینیک الزامی است.',
            'manager_national_code.digits'   => 'کد ملی باید دقیقاً ۱۰ رقم باشد.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => collect($validator->errors()->all())->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // ۱. بررسی وضعیت فعلی کلینیک برای جلوگیری از تغییر پس از تأیید یا ارسال پیامک تکراری
        $existingClinic = DB::table('beauty_clinic_info')
            ->where('user_id', $clinicId)
            ->first();

        if ($existingClinic && ($existingClinic->document_status ?? null) === 'approved') {
            return response()->json([
                'status'  => false,
                'message' => 'مدارک شما قبلاً تأیید شده است و امکان تغییر اطلاعات هویتی مدیر وجود ندارد.',
            ], 403);
        }

        if (
            $existingClinic &&
            (bool) ($existingClinic->is_national_code_verified ?? false) &&
            $existingClinic->manager_phone === $phone &&
            $existingClinic->manager_national_code === $nationalCode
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
        $hourlyLimitKey = "beauty_manager_otp_hourly:{$clinicId}";
        $hourlyCount    = (int) Cache::get($hourlyLimitKey, 0);

        if ($hourlyCount >= 10) {
            return response()->json([
                'status'  => false,
                'message' => 'تعداد درخواست‌های کد تأیید شما در یک ساعت گذشته به سقف مجاز رسیده است. لطفاً ساعتی دیگر تلاش کنید.',
            ], 429);
        }

        // ۳. قفل اتمیک Cooldown (۱۲۰ ثانیه) برای جلوگیری از درخواست‌های هم‌زمان (Race Condition)
        $cooldownSeconds = 120;
        $cooldownKey     = "beauty_manager_otp_cooldown:{$clinicId}";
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

        // ۴. تولید کد ۴ رقمی ایمن از نظر رمزنگاری
        $code = (string) random_int(1000, 9999);

        // ۵. ارسال پیامک با کاوه‌نگار
        try {
            $apiKey = config('services.kavenegar.api_key') ?: env('KAVENEGAR_API_KEY');

            if (empty($apiKey)) {
                throw new \RuntimeException('KAVENEGAR_API_KEY is not configured.');
            }

            $k = new KavenegarApi($apiKey);
            $k->VerifyLookup($phone, $code, '', '', 'medira-verify', 'sms');
        } catch ( \Throwable $e) {
            // آزاد کردن قفل در صورت خطای پیامک برای امکان تلاش مجدد فوری
            Cache::forget($cooldownKey);

            Log::error('Kavenegar OTP send failed for beauty clinic manager', [
                'clinic_id' => $clinicId,
                'phone'     => $this->maskPhone($phone),
                'error'     => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'خطا در ارتباط با سرویس پیامک. لطفاً لحظاتی دیگر تلاش کنید.',
            ], 500);
        }

        // ۶. ثبت در جدول otp_codes مطابق ساختار پروژه
        DB::table('otp_codes')->insert([
            'code'       => $code,
            'mobile'     => $phone,
            'created_at' => now(),
        ]);

        // ۷. ذخیره وضعیت کامل OTP در کش برای اعتبارسنجی امن همراه با کد ملی و شمارش خطاها
        $otpTtlSeconds = 120;
        $cacheKey      = "beauty_manager_otp:{$clinicId}";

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
            'message'          => 'کد تأیید ۴ رقمی به شماره موبایل مدیر کلینیک ارسال شد.',
            'already_verified' => false,
            'data'             => $responseData,
        ]);
    }

    /**
     * تبدیل ارقام فارسی و عربی به انگلیسی و حذف فاصله‌ها و خط تیره
     */


    /**
     * اعتبارسنجی الگوریتم رسمی رقم کنترلی کد ملی ایران
     */
    private function isValidIranianNationalCode(string $code): bool
    {
        if (!preg_match('/^\d{10}$/', $code)) {
            return false;
        }

        if (preg_match('/^(\d)\1{9}$/', $code)) {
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

    /**
     * ماسک کردن شماره موبایل برای نمایش امن در پاسخ و لاگ
     */
    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) {
            return $phone;
        }

        return substr($phone, 0, 4) . '***' . substr($phone, -4);
    }

    /**
     * نرمال‌سازی شماره موبایل ایران به فرمت استاندارد 11 رقمی (09XXXXXXXXX)
     */
    private function normalizeIranPhone(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        // ۱. تبدیل ارقام فارسی و عربی به انگلیسی
        $phone = $this->cleanDigits($value);

        // ۲. حذف کاراکترهای کنترلی/جهت متن نامرئی (مثل LRM، RLM، ZWNJ در کپی از مخاطبین و پیام‌رسان‌ها)
        $cleaned        = preg_replace('/[\p{Cf}\s]+/u', '', $phone) ?? '';
        $hasLeadingPlus = str_starts_with($cleaned, '+');

        // ۳. استخراج فقط ارقام (حذف پرانتز، خط تیره، نقطه و غیره)
        $digitsOnly = preg_replace('/\D+/', '', $cleaned) ?? '';

        if ($digitsOnly === '') {
            return '';
        }

        // ۴. مدیریت پیش‌شماره 0098 (هم 0098912... و هم اشتباه رایج 00980912...)
        if (str_starts_with($digitsOnly, '0098')) {
            $rest = substr($digitsOnly, 4);

            if (str_starts_with($rest, '09') && strlen($rest) === 11) {
                return $rest;
            }

            if (str_starts_with($rest, '9') && strlen($rest) === 10) {
                return '0' . $rest;
            }
        }

        // ۵. مدیریت پیش‌شماره +98 یا 98 (هم +98912... و هم اشتباه رایج +980912...)
        if (str_starts_with($digitsOnly, '98')) {
            $rest = substr($digitsOnly, 2);

            if (str_starts_with($rest, '09') && strlen($rest) === 11) {
                return $rest;
            }

            if (str_starts_with($rest, '9') && strlen($rest) === 10) {
                return '0' . $rest;
            }
        }

        // ۶. مدیریت شماره ۱۰ رقمی بدون صفر اول (مثال: 9123456789)
        // شرط !$hasLeadingPlus مانع تبدیل اشتباه شماره‌های خارجی با کد کشور شروع‌شونده با +9 می‌شود
        if (!$hasLeadingPlus && str_starts_with($digitsOnly, '9') && strlen($digitsOnly) === 10) {
            return '0' . $digitsOnly;
        }

        // ۷. بازگرداندن مقدار اصلی برای حالت استاندارد 09XXXXXXXXX یا رد شدن در Validator
        return $hasLeadingPlus ? ('+' . $digitsOnly) : $digitsOnly;
    }
}
