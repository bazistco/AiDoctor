<?php

namespace App\Http\Controllers\Api\Doctor;

use App\Http\Controllers\Controller;
use App\Services\Payment\OrderService;
use App\Services\Payment\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;


class DoctorProfileController extends Controller
{
    public function toggleStatus(Request $request)
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'status' => 'nullable|in:0,1,true,false',
        ]);

        try {
            $doctor = DB::table('doctor_info')->where('user_id', $userId)->first();

            if (!$doctor) {
                return response()->json([
                    'status' => 404,
                    'message' => 'پروفایل پزشک یافت نشد.'
                ], 404);
            }

            // تعیین وضعیت جدید (اگر فرانت مقدار فرستاده بود اعمال کند، در غیر این صورت معکوس کند)
            if ($request->has('status')) {
                $newStatus = filter_var($validated['status'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            } else {
                $newStatus = ($doctor->status == 1) ? 0 : 1;
            }

            DB::table('doctor_info')
                ->where('user_id', $userId)
                ->update([
                    'status' => $newStatus,
                    'updated_at' => now(),
                ]);

            return response()->json([
                'status' => 200,
                'message' => $newStatus == 1 ? 'وضعیت پزشک به فعال تغییر یافت.' : 'وضعیت پزشک به غیرفعال تغییر یافت.',
                'data' => [
                    'status' => $newStatus,
                    'is_active' => (bool)$newStatus,
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 500,
                'message' => 'خطا در تغییر وضعیت پزشک.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function updateProfile(Request $request)
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'gender' => 'nullable|in:0,1',
            'bio' => 'nullable|string',
            'address' => 'nullable|string',
            'phone' => 'nullable|string|max:20',
            'office_phone' => 'nullable|string|max:20',
            'visit_price' => 'nullable|numeric|min:0',
            'phone_consultation_price' => 'nullable|numeric|min:0',
            'video_consultation_price' => 'nullable|numeric|min:0',
            'is_text_consultation_enabled' => 'nullable|in:0,1,true,false',
            'text_consultation_price' => 'nullable|numeric|min:0',
            'experience' => 'nullable|integer',
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
        ]);

        try {
            DB::beginTransaction();

            // 1. آپدیت جدول users
            $userData = [];
            if ($request->has('name')) $userData['name'] = $validated['name'];
            if ($request->has('email')) $userData['email'] = $validated['email'];
//            if ($request->has('phone')) $userData['phone'] = $validated['phone'];
            if ($request->has('gender')) $userData['gender'] = $validated['gender'];

            if (!empty($userData)) {
                DB::table('users')->where('id', $userId)->update($userData);
            }

            // 2. آپدیت جدول doctor_info
            $doctorData = [];
            if ($request->has('name')) $doctorData['name'] = $validated['name'];
            if ($request->has('bio')) $doctorData['bio'] = $validated['bio'];
            if ($request->has('address')) $doctorData['address'] = $validated['address'];
            if ($request->has('office_phone')) $doctorData['phone'] = $validated['office_phone'];
            if ($request->has('visit_price')) $doctorData['visit_price'] = $validated['visit_price']*10;
            if ($request->has('phone_consultation_price')) $doctorData['phone_consultation_price'] = $validated['phone_consultation_price']*10;
            if ($request->has('video_consultation_price')) $doctorData['video_consultation_price'] = $validated['video_consultation_price']*10;
            if ($request->has('experience')) $doctorData['experience'] = $validated['experience'];

            // وضعیت و تعرفه مشاوره متنی
            if ($request->has('is_text_consultation_enabled')) {
                $isEnabled = filter_var($request->input('is_text_consultation_enabled'), FILTER_VALIDATE_BOOLEAN);
                $doctorData['is_text_consultation_enabled'] = $isEnabled ? 1 : 0;

                // در صورت غیرفعال بودن، قیمت متنی ریست یا مقدار دریافتی درج می‌شود
                $doctorData['text_consultation_price'] = $isEnabled
                    ? ($validated['text_consultation_price'] ?? 0)
                    : 0;
            }

            // هندل کردن آپلود تصویر
            if ($request->hasFile('avatar')) {
                $path = $request->file('avatar')->store('avatars', 'public');
                $doctorData['image_url'] = $path;
                $doctorData['is_avatar_verified']=0;
            }

            if (!empty($doctorData)) {
                DB::table('doctor_info')->where('user_id', $userId)->update($doctorData);
            }

            DB::commit();

            return response()->json([
                'status' => 200,
                'message' => 'پروفایل با موفقیت بروزرسانی شد.',
                'avatar_url' => isset($path) ? asset('storage/' . $path) : null
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 500,
                'message' => 'خطا در بروزرسانی پروفایل.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function getDocumentsStatus(Request $request)
    {
        $user = $request->user();
        $doctorInfo = DB::table('doctor_info')->where('user_id', $user->id)->first();

        if (!$doctorInfo) {
            return response()->json([
                'status' => 'not_uploaded',
                'national_code' => null,
                'medical_code' => null,
                'national_card_image' => null,
                'medical_council_card_image' => null,
                'clinic_license_image' => null,
                'rejection_reason' => null,
                'documents' => null,
            ]);
        }

        // بررسی پسوند برای تفکیک تصویر یا PDF در پیش‌نمایش
        $getFileType = function ($path) {
            if (!$path) return null;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            return in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) ? 'image' : 'pdf';
        };

        return response()->json([
            'status' => $doctorInfo->document_status ?? 'not_uploaded',
            'national_code' => $doctorInfo->national_code ?? null,
            'medical_code' => $doctorInfo->medical_code ?? null,
            'rejection_reason' => $doctorInfo->document_rejection_reason ?? null,
            'documents' => [
                'national_card' => [
                    'exists' => !empty($doctorInfo->national_card_image),
                    'type' => $getFileType($doctorInfo->national_card_image),
                    'download_url' => !empty($doctorInfo->national_card_image)
                        ? secure_url('/api/doctor/documents/download?type=national_card')
                        : null,
                ],
                'medical_council_card' => [
                    'exists' => !empty($doctorInfo->medical_council_card_image),
                    'type' => $getFileType($doctorInfo->medical_council_card_image),
                    'download_url' => !empty($doctorInfo->medical_council_card_image)
                        ? secure_url('/api/doctor/documents/download?type=medical_council_card')
                        : null,
                ],
                'clinic_license' => [
                    'exists' => !empty($doctorInfo->clinic_license_image),
                    'type' => $getFileType($doctorInfo->clinic_license_image),
                    'download_url' => !empty($doctorInfo->clinic_license_image)
                        ? secure_url('/api/doctor/documents/download?type=clinic_license')
                        : null,
                ],
            ]
        ]);
    }


    /**
     * آپلود مدارک و قرار دادن وضعیت در حالت 'pending'
     */
    public function uploadDocuments(Request $request)
    {
        $user = $request->user();

        // پاکسازی و تبدیل اعداد فارسی/عربی به انگلیسی
        $cleanInput = function ($str) {
            if ($str === null) return $str;
            $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
            $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
            $num     = range(0, 9);
            return trim(str_replace($arabic, $num, str_replace($persian, $num, (string) $str)));
        };

        $request->merge([
            'national_code' => $cleanInput($request->input('national_code')),
            'medical_code'  => $cleanInput($request->input('medical_code')),
        ]);

        $existingDoctor = DB::table('doctor_info')->where('user_id', $user->id)->first();

        $validator = Validator::make($request->all(), [
            'national_code' => [
                'required',
                'string',
                'digits:10',
                // Rule::unique('doctor_info', 'national_code')->ignore($existingDoctor?->id),
            ],
            'medical_code' => [
                'required',
                'string',
                'max:20',
                // Rule::unique('doctor_info', 'medical_code')->ignore($existingDoctor?->id),
            ],
            'national_card_image'        => 'required|file|mimes:jpeg,png,jpg,pdf|max:10240',
            'medical_council_card_image' => 'required|file|mimes:jpeg,png,jpg,pdf|max:10240',
            // ⬇️ اختیاری است، فقط اگر فایل ارسال شد اعتبارسنجی شود
            'clinic_license_image'       => 'nullable|file|mimes:jpeg,png,jpg,pdf|max:10240',
        ], [
            // ---- کد ملی ----
            'national_code.required' => 'وارد کردن کد ملی الزامی است.',
            'national_code.string'   => 'کد ملی باید به صورت متن وارد شود.',
            'national_code.digits'   => 'کد ملی باید دقیقاً ۱۰ رقم و بدون حرف یا فاصله باشد.',
            'national_code.unique'   => 'این کد ملی قبلاً در سامانه ثبت شده است.',

            // ---- شماره نظام پزشکی ----
            'medical_code.required' => 'وارد کردن شماره نظام پزشکی الزامی است.',
            'medical_code.string'   => 'شماره نظام پزشکی باید به صورت متن وارد شود.',
            'medical_code.max'      => 'شماره نظام پزشکی نباید بیشتر از ۲۰ کاراکتر باشد.',
            'medical_code.unique'   => 'این شماره نظام پزشکی قبلاً در سامانه ثبت شده است.',

            // ---- کارت ملی ----
            'national_card_image.required' => 'بارگذاری تصویر کارت ملی الزامی است.',
            'national_card_image.file'     => 'فایل کارت ملی معتبر نیست.',
            'national_card_image.mimes'    => 'فرمت کارت ملی باید jpg، jpeg، png یا pdf باشد.',
            'national_card_image.max'      => 'حجم فایل کارت ملی نباید بیشتر از ۱۰ مگابایت باشد.',
            'national_card_image.uploaded' => 'بارگذاری فایل کارت ملی ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',

            // ---- کارت نظام پزشکی ----
            'medical_council_card_image.required' => 'بارگذاری تصویر کارت نظام پزشکی الزامی است.',
            'medical_council_card_image.file'     => 'فایل کارت نظام پزشکی معتبر نیست.',
            'medical_council_card_image.mimes'    => 'فرمت کارت نظام پزشکی باید jpg، jpeg، png یا pdf باشد.',
            'medical_council_card_image.max'      => 'حجم فایل کارت نظام پزشکی نباید بیشتر از ۱۰ مگابایت باشد.',
            'medical_council_card_image.uploaded' => 'بارگذاری فایل کارت نظام پزشکی ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',

            // ---- پروانه مطب (اختیاری) ----
            'clinic_license_image.file'     => 'فایل پروانه مطب معتبر نیست.',
            'clinic_license_image.mimes'    => 'فرمت پروانه مطب باید jpg، jpeg، png یا pdf باشد.',
            'clinic_license_image.max'      => 'حجم فایل پروانه مطب نباید بیشتر از ۱۰ مگابایت باشد.',
            'clinic_license_image.uploaded' => 'بارگذاری فایل پروانه مطب ناموفق بود. سقف حجم مجاز سرور را بررسی کنید.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => collect($validator->errors()->all())->first() ?? 'اطلاعات ارسالی معتبر نیست.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $folder = "doctor_documents/{$user->id}";

        // ---- فقط اگر فایل واقعاً ارسال شده باشد ذخیره میشود ----
        $nationalCardPath   = $request->file('national_card_image')->store($folder, 'local');
        $medicalCouncilPath = $request->file('medical_council_card_image')->store($folder, 'local');

        $clinicLicensePath = $request->hasFile('clinic_license_image')
            ? $request->file('clinic_license_image')->store($folder, 'local')
            : ($existingDoctor->clinic_license_image ?? null); // ← حفظ مدرک قبلی

        $data = [
            'national_code'              => $request->input('national_code'),
            'medical_code'               => $request->input('medical_code'),
            'national_card_image'        => $nationalCardPath,
            'medical_council_card_image' => $medicalCouncilPath,
            'has_uploaded_documents'     => 1,
            'document_status'            => 'pending',
            'document_rejection_reason'  => null,
            'updated_at'                 => now(),
        ];

        // فقط اگر فایل پروانه آپلود شده یا از قبل مقداری وجود دارد، فیلد را ست کن
        if ($clinicLicensePath) {
            $data['clinic_license_image'] = $clinicLicensePath;
        }

        DB::table('doctor_info')->updateOrInsert(
            ['user_id' => $user->id],
            $data
        );

        return response()->json([
            'status'          => 200,
            'message'         => 'مدارک و اطلاعات هویتی با موفقیت بارگذاری شد و در انتظار بررسی ادمین قرار گرفت.',
            'document_status' => 'pending',
        ]);
    }


    /**
     * دانلود/مشاهده امن مدارک
     */
    public function downloadDoctorDocument(Request $request, $type = null)
    {
        $origin = $request->header('Origin') ?: '*';

        $corsHeaders = [
            'Access-Control-Allow-Origin'      => $origin,
            'Access-Control-Allow-Methods'     => 'GET, OPTIONS',
            'Access-Control-Allow-Headers'     => 'Authorization, Content-Type, Accept, Origin, X-Requested-With',
            'Access-Control-Allow-Credentials' => 'true',
        ];

        // اگر درخواست پیش‌پرواز (Preflight) بود
        if ($request->isMethod('OPTIONS')) {
            return response('', 200, $corsHeaders);
        }

        $type = $type ?? $request->query('type') ?? $request->input('type');

        $allowedTypes = [
            'national_card'        => 'national_card_image',
            'medical_council_card' => 'medical_council_card_image',
            'clinic_license'       => 'clinic_license_image',
        ];

        if (!$type || !array_key_exists($type, $allowedTypes)) {
            return response()->json([
                'status'  => false,
                'message' => 'نوع مدرک نامعتبر یا ارسال نشده است.'
            ], 400, $corsHeaders);
        }

        $column = $allowedTypes[$type];

        $doctor = $request->user();
        $docRecord = DB::table('doctor_info')->where('user_id', $doctor->id)->first();

        if (!$docRecord || empty($docRecord->$column)) {
            return response()->json([
                'status'  => false,
                'message' => 'مدرک مورد نظر ثبت نشده است.'
            ], 404, $corsHeaders);
        }

        $filePath = $docRecord->$column;

        if (!Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'status'  => false,
                'message' => 'فایل مدرک در سرور یافت نشد.'
            ], 404, $corsHeaders);
        }

        $mimeType = Storage::disk('local')->mimeType($filePath);
        $fileName = basename($filePath);

        // ادغام هدرهای CORS با هدر فایل
        return Storage::disk('local')->response(
            $filePath,
            $fileName,
            array_merge([
                'Content-Type'        => $mimeType,
                'Content-Disposition' => 'inline; filename="' . $fileName . '"',
            ], $corsHeaders)
        );
    }



    public function finance(Request $request)
    {
        $userId = auth()->id();
        $period = $request->input('period', 'month');

        $wallet = DB::table('wallets')->where('user_id', $userId)->first();

        if (!$wallet) {
            return response()->json(['status' => 404, 'message' => 'کیف پول یافت نشد'], 404);
        }

        $now = Carbon::now();

        $query = DB::table('wallet_transactions as wt')
            ->leftJoin('orders as o', function ($join) {
                $join->on('o.id', '=', 'wt.subject_id')
                    ->where('o.reason_id', '=', 1)
                    ->where('wt.subject_type', '=', 2);
            })
            ->leftJoin('appointment_slots as ap', 'ap.id', '=', 'o.reason_ref')
            ->leftJoin('users as u', 'u.id', '=', 'ap.patient_id')
            ->where('wt.wallet_id', $wallet->id)
            ->select(
                'wt.id',
                'wt.amount',
                'wt.type',
                'wt.created_at',
                'wt.description',
                'o.reason_ref',
                'u.name',
                'u.phone'
            );

        if ($period === 'day') {
            $query->whereDate('wt.created_at', $now->toDateString());
        } elseif ($period === 'week') {
            $query->where('wt.created_at', '>=', $now->copy()->subDays(7));
        } elseif ($period === 'month') {
            $query->where('wt.created_at', '>=', $now->copy()->subDays(30));
        }

        $transactions = $query->orderBy('wt.created_at', 'desc')->get();

        $totalIncome = $transactions->where('type', 1)->sum('amount');

        $rows = $transactions->map(function ($trx) {
            return [
                'id'           => $trx->id,
                'code'         => 'TRX-' . $trx->id,
                'amount'       => (float) $trx->amount,
                'type'         => (int) $trx->type,
                'description'  => $trx->description ?? 'تراکنش سیستمی',
                'date'         => Carbon::parse($trx->created_at)->format('Y-m-d H:i:s'),
                'reason_ref'   => $trx->reason_ref,
                'patientName'  => $trx->name,
                'patientPhone' => $trx->phone,
            ];
        })->values();
        $adWallet = DB::table('doctor_ad_wallets')
            ->where('doctor_id', $userId)
            ->first();

        $currentBalance = $adWallet ? (float) $adWallet->balance : 0.0;
        return response()->json([
            'status' => 200,
            'data'   => [
                'ad_wallet_balance'=> $currentBalance,
                'wallet_balance'=> $wallet->balance,
                'balance'     => $wallet->balance,
                'totalIncome' => $totalIncome,
                'rows'        => $rows,
            ]
        ]);
    }
    public function getProfile(Request $request)
    {
        $doctorId = $request->user()->id;

        $profile = DB::table('users')
            ->leftJoin('doctor_info', 'users.id', '=', 'doctor_info.user_id')
            ->leftJoin('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
            ->leftJoin('provinces', 'users.province_id', '=', 'provinces.id')
            ->leftJoin('cities', 'users.city_id', '=', 'cities.id')
            ->where('users.id', $doctorId)
            ->where('users.role', 'doctor')
            ->select(
                'users.id',
                'users.name as user_name',
                'users.email',
                'users.phone as user_phone',
                'users.gender',
                'users.avatar',
                'users.national_code',
                'users.province_id',
                'users.city_id',
                'users.is_verify',
                'doctor_info.status',
                'provinces.name as province_name',
                'cities.name as city_name',
                'doctor_info.name as doctor_name',
                'doctor_info.bio',
                'doctor_info.visit_price',
                'doctor_info.experience',
                'doctor_info.address',
                'doctor_info.phone as office_phone',
                'doctor_info.visit_count',
                'doctor_info.rating',
                'doctor_info.image_url',
                'doctor_info.is_vip',
                'doctor_info.medical_code',
                'doctor_info.rank',
                'doctor_info.reviews',
                'doctor_info.document_status',
                'doctor_info.recommendation',
                'doctor_info.has_paid_subscription',
                'doctor_info.has_uploaded_documents',
                'doctor_info.phone_consultation_price',
                'doctor_info.video_consultation_price',
                'doctor_info.is_text_consultation_enabled',
                'doctor_info.text_consultation_price',
                'specialties.name as specialty_name'
            )
            ->first();

        if (!$profile) {
            return response()->json(['message' => 'پروفایل یافت نشد.'], 404);
        }

        if (!empty($profile->image_url)) {
            $profile->image_url = asset('storage/' . $profile->image_url);
        }

        return response()->json([
            'doctor' => [
                'id' => $profile->id,
                'name' => $profile->doctor_name ?? $profile->user_name,
                'email' => $profile->email,
                'phone' => $profile->user_phone,
                'office_phone' => $profile->office_phone,
                'gender' => $profile->gender == 1 ? 'مرد' : 'زن',
                'avatar' => $profile->avatar,
                'image_url' => $profile->image_url,
                'is_verify' => (bool) $profile->is_verify,
                'is_vip' => (bool) $profile->is_vip,
                'status' => $profile->status,
                'bio' => $profile->bio,
                'specialty' => $profile->specialty_name,
                'visit_price' => (int) $profile->visit_price/10,
                'phone_consultation_price' => (int) $profile->phone_consultation_price/10,
                'video_consultation_price' => (int) $profile->video_consultation_price/10,
                'is_text_consultation_enabled' => (bool) ($profile->is_text_consultation_enabled ?? false),
                'text_consultation_price' => (int) ($profile->text_consultation_price/10 ?? 0),
                'experience' => $profile->experience,
                'address' => $profile->address,
                'province_id' => $profile->province_id,
                'city_id' => $profile->city_id,
                'province' => $profile->province_name,
                'city' => $profile->city_name,
                'visit_count' => (int) $profile->visit_count,
                'rating' => (float) $profile->rating,
                'medical_code' => $profile->medical_code,
                'national_code' => $profile->national_code,
                'rank' => $profile->rank,
                'reviews' => (int) $profile->reviews,
                'recommendation' => (int) $profile->recommendation,
                'has_paid_subscription' => (int) $profile->has_paid_subscription,
                'has_uploaded_documents' => (int) $profile->has_uploaded_documents,
                'document_status' => $profile->document_status,
            ]
        ]);
    }
    public function paySubscriptionFee(Request $request, OrderService $orderService, PaymentService $paymentService)
    {
        $doctorId = $request->user()->id;

        // بررسی اینکه آیا از قبل پرداخت کرده است یا خیر
//        if ($request->user()->has_paid_subscription) {
//            return response()->json(['success' => false, 'message' => 'شما قبلاً حق اشتراک را پرداخت کرده‌اید.'], 400);
//        }

        $feeAmount = 8990000; // مبلغ حق اشتراک ورود به سیستم (مثلاً ۲۵۰ هزار تومان)
//        $feeAmount = 15000;
       DB::beginTransaction();
        try {
            // ایجاد سفارش با reason_id = 8 و reason_ref = $doctorId
            $orderResult = $orderService->createOrReuse(
                userId: $doctorId,
                reasonId: 8,
                reasonRef: $doctorId,
                amount: $feeAmount,
                description: "حق اشتراک عضویت پزشک"
            );

            $callbackUrl = 'https://mediraai.com/api/pg/call_back';

            $paymentResult = $paymentService->initiate(
                orderId:     $orderResult['order_id'],
                userId:      $doctorId,
                callbackUrl: $callbackUrl
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'انتقال به درگاه...',
                'data' => [
                    'payment_url' => $paymentResult['payment_url'],
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'خطا در ایجاد سفارش.'], 500);
        }
    }
}
