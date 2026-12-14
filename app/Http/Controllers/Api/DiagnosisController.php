<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\QuizService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Redis;

class DiagnosisController extends Controller
{
    private string $ApiUrl = 'http://185.222.163.113:8000';

    public function registerDoctorClick(Request $request, $doctorId)
    {
        $searchTerm = trim((string) $request->input('query', ''));
        $searcherIp = request()->ip();
        $userAgent = request()->userAgent();
        $searcherId = auth()->check() ? auth()->id() : null;
        $now = now();

        // اگر کاربری بدون جستجو روی دکتری کلیک کرده، هزینه‌ای ندارد
        if ($searchTerm === '') {
            return response()->json(['success' => true, 'message' => 'No keyword provided.']);
        }

        // ۱. پیدا کردن کلمه کلیدی
        $keyword = DB::table('keywords')->where('word', $searchTerm)->first();
        if (!$keyword) {
            return response()->json(['success' => true, 'message' => 'Keyword not found.']);
        }

        // ۲. بررسی اشتراک فعال پزشک برای این کلمه کلیدی
        $subscription = DB::table('doctor_keyword_subscriptions')
            ->where('doctor_id', $doctorId)
            ->where('keyword_id', $keyword->id)
            ->where('is_active', 1)
            ->where('expires_at', '>', $now)
            ->first();

        if (!$subscription) {
            return response()->json(['success' => true, 'message' => 'Doctor not subscribed to this keyword.']);
        }

        // ۳. بررسی پلن فعال برای محاسبه ضریب (Multiplier)
        $activePlan = DB::table('doctor_subscriptions as ds')
            ->join('doctor_plans as dp', 'ds.plan_id', '=', 'dp.id')
            ->where('ds.doctor_id', $doctorId)
            ->where('ds.status', 1)
            ->where('ds.expires_at', '>', $now)
            ->select('dp.multiplier')
            ->first();

        $multiplier = $activePlan ? (float) $activePlan->multiplier : 1.0;

        // محاسبه هزینه نهایی کلیک
        $cost = (float) $keyword->base_click_tariff * $multiplier;

        if ($cost > 0) {
            DB::transaction(function () use ($doctorId, $keyword, $cost, $searcherIp, $userAgent, $searcherId, $now) {
                // 🟢 استفاده از جدول کیف پول مجازی تبلیغات پزشک با قفل برای جلوگیری از Race Condition
                $adWallet = DB::table('doctor_ad_wallets')
                    ->where('doctor_id', $doctorId)
                    ->lockForUpdate()
                    ->first();

                // بررسی وجود کیف پول و داشتن موجودی کافی
                if ($adWallet && (float) $adWallet->balance >= $cost) {
                    $newBalance = (float) $adWallet->balance - $cost;

                    // ثبت لاگ کلیک
                    $logId = DB::table('keyword_consumption_logs')->insertGetId([
                        'doctor_id'   => $doctorId,
                        'keyword_id'  => $keyword->id,
                        'ip_address'  => $searcherIp,
                        'user_id'     => $searcherId,
                        'action_type' => 'click', // ثبت به عنوان کلیک
                        'cost'        => $cost,
                        'created_at'  => $now,
                    ]);

                    // 🟢 ثبت تراکنش در جدول تراکنش‌های کیف پول مجازی
                    DB::table('doctor_ad_wallet_transactions')->insert([
                        'doctor_id'     => $doctorId,
                        'amount'        => -$cost, // مقدار منفی برای کسر هزینه
                        'balance_after' => $newBalance,
                        'type'          => 3, // ۳ = کسر هزینه سرچ/کلیک
                        'subject_type'  => 'keyword_consumption_log',
                        'subject_id'    => $logId,
                        'description'   => "کسر هزینه کلیک برای کلمه کلیدی {$keyword->word}",
                        'created_at'    => $now,
                        'updated_at'    => $now,
                    ]);

                    // آپدیت موجودی نهایی کیف پول مجازی
                    DB::table('doctor_ad_wallets')
                        ->where('doctor_id', $doctorId)
                        ->update([
                            'balance'    => $newBalance,
                            'updated_at' => $now,
                        ]);
                } else {
                    // موجودی کیف پول مجازی کافی نیست -> غیرفعال‌سازی موقت اشتراک کلمه کلیدی
                    DB::table('doctor_keyword_subscriptions')
                        ->where('doctor_id', $doctorId)
                        ->where('keyword_id', $keyword->id)
                        ->update([
                            'is_active'  => 0,
                            'updated_at' => $now
                        ]);
                }
            });
        }

        return response()->json(['success' => true]);
    }

    public function getRecommendations($id)
    {
        $recommenders = DB::table('doctor_recommendations')
            ->join('users', 'doctor_recommendations.recommender_id', '=', 'users.id')
            ->join('doctor_info', 'users.id', '=', 'doctor_info.user_id')
            ->leftJoin('specialties', 'doctor_info.specialty_id', '=', 'specialties.id') // اضافه کردن جوین با جدول تخصص‌ها
            ->where('doctor_recommendations.recommended_id', $id)
            ->select(
                'users.id',
                'users.name',
                'specialties.name as specialty_name', // دریافت نام تخصص
                'doctor_info.image_url'
            )
            ->get();

        // بررسی اینکه آیا کاربر فعلی (اگر پزشک است) این پزشک را پیشنهاد داده یا خیر
        $isRecommendedByMe = false;
        $userId = auth()->id();

        if ($userId) {
            $exists = DB::table('doctor_recommendations')
                ->where('recommender_id', $userId)
                ->where('recommended_id', $id)
                ->exists();
            $isRecommendedByMe = $exists;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'recommenders' => $recommenders,
                'is_recommended_by_me' => $isRecommendedByMe
            ]
        ]);
    }



    // ثبت یا لغو پیشنهاد پزشک
    public function toggleRecommendation(Request $request, $id)
    {
        $recommenderId = auth()->id();

        // اطمینان از اینکه کاربر درخواست دهنده خودش پزشک است (بر اساس نقش)
        $userRole = DB::table('users')->where('id', $recommenderId)->value('role');
        if ($userRole !== 'doctor') {
            return response()->json(['message' => 'فقط پزشکان می‌توانند همکاران را پیشنهاد دهند'], 403);
        }

        if ($recommenderId == $id) {
            return response()->json(['message' => 'شما نمی‌توانید خودتان را پیشنهاد دهید'], 400);
        }

        $exists = DB::table('doctor_recommendations')
            ->where('recommender_id', $recommenderId)
            ->where('recommended_id', $id)
            ->exists();

        if ($exists) {
            // حذف پیشنهاد (لغو)
            DB::table('doctor_recommendations')
                ->where('recommender_id', $recommenderId)
                ->where('recommended_id', $id)
                ->delete();

            return response()->json(['success' => true, 'message' => 'پیشنهاد شما لغو شد', 'is_recommended' => false]);
        } else {
            // ثبت پیشنهاد جدید
            DB::table('doctor_recommendations')->insert([
                'recommender_id' => $recommenderId,
                'recommended_id' => $id,
                'created_at' => now()
            ]);

            return response()->json(['success' => true, 'message' => 'پزشک با موفقیت پیشنهاد داده شد', 'is_recommended' => true]);
        }
    }
    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'messages'           => 'required|array|min:1',
            'messages.*.role'    => 'required|in:user,assistant',
            'messages.*.content' => 'nullable|string',
            'session_id'         => 'nullable|string',
            'image'              => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    $base64Data = preg_replace('#^data:image/\w+;base64,#i', '', $value);
                    $decodedData = base64_decode($base64Data, true);
                    if ($decodedData === false || strlen($decodedData) > (300 * 1024)) {
                        $fail('تصویر ارسالی نامعتبر است یا حجم آن بیشتر از ۳۰۰ کیلوبایت است.');
                    }
                },
            ],
        ]);

        $messages  = $validated['messages'];
        $sessionId = $validated['session_id'] ?? (string) Str::uuid();

        $firstUserMsg = collect($messages)->last(fn($m) => $m['role'] === 'user');
        $history      = collect($messages)->slice(1)->values()->toArray();

        $textContent = trim($firstUserMsg['content'] ?? '');

        try {
            // ۱. ذخیره پیام کاربر در دیتابیس
            $userContentToSave = !empty($textContent) ? $textContent : null;
            if (!empty($validated['image'])) {
                $userContentToSave = trim(($userContentToSave ?? '') . "\n[کاربر یک تصویر نیز ارسال کرده است]");
            }

            DB::table('ai_messages')->insert([
                'user_id'    => auth()->id(),
                'session_id' => $sessionId,
                'role'       => 'user',
                'content'    => $userContentToSave,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // ۲. آماده‌سازی Payload برای FastAPI
            $aiPayload = [
                'symptoms' => !empty($textContent) ? $textContent : 'تصویر ارسال‌شده را بررسی و در صورت امکان دارو/نسخه را تحلیل کنید.',
                'history'  => $history,
            ];

            if (!empty($validated['image'])) {
                $aiPayload['image'] = $validated['image'];
            }

            // ۳. ارتباط با میکروسرویس هوش مصنوعی
            $response = Http::timeout(60)->post("http://185.222.163.113:8000/chat", $aiPayload);

            if (!$response->successful()) {
                return response()->json(['success' => false, 'message' => 'خطا در دریافت پاسخ از سرور هوش مصنوعی'], 500);
            }

            $data          = $response->json();
            $status        = $data['status'] ?? null;
            $diagnosisData = null;

            // ۴. لاگ و غنی‌سازی دیتای دارو
            if ($status === 'drug_info' || $status === 'irrelevant_image') {
                DB::table('api_request_logs')->insert([
                    'user_id'    => auth()->id(),
                    'endpoint'   => $request->path(),
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                // افزودن لیست داروخانه‌های طرف قرارداد/نمونه به خروجی دارو
                if ($status === 'drug_info') {
                    $data['pharmacies'] = $this->getMockPharmacies();
                    $diagnosisData = $data;
                }
            }

            // ۵. در صورتی که پاسخ، تشخیص بالینی نهایی بود
            if ($status === 'complete' && isset($data['diagnosis'])) {
                DB::table('api_request_logs')->insert([
                    'user_id'    => auth()->id(),
                    'endpoint'   => $request->path(),
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                $data = $this->enrichDiagnosisData($data, 1);
                $diagnosisData = $data;

                if (auth()->check()) {
                    $userId = auth()->id();
                    $key = "diagnosis_{$userId}_" . now()->timestamp;
                    Cache::put($key, $data, now()->addDays(7));

                    $userKeysKey = "user_diagnosis_keys_{$userId}";
                    $keys = Cache::get($userKeysKey, []);
                    $keys[] = $key;
                    Cache::put($userKeysKey, $keys, now()->addDays(7));
                }
            }

            // ۶. ثبت پاسخ دستیار در دیتابیس
            DB::table('ai_messages')->insert([
                'user_id'        => auth()->id(),
                'session_id'     => $sessionId,
                'role'           => 'assistant',
                'content'        => $data['message'] ?? ($data['drug_details']['description'] ?? ''),
                'status'         => $status,
                'diagnosis_data' => $diagnosisData ? json_encode($diagnosisData, JSON_UNESCAPED_UNICODE) : null,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            return response()->json([
                'success'    => true,
                'data'       => $data,
                'session_id' => $sessionId,
            ]);

        } catch (\Exception $e) {
            Log::error('Chat API Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine()
            ]);
            return response()->json(['success' => false, 'message' => 'خطا در پردازش درخواست'], 500);
        }
    }
    /**
     * دریافت لیست داروخانه‌های نمونه جهت استعلام یا ثبت سفارش دارو
     */
    private function getMockPharmacies(): array
    {
        return [
            [
                'id'           => 1,
                'name'         => 'داروخانه شبانه‌روزی دکتر محمدی',
                'phone'        => '021-88776655',
                'address'      => 'تهران، خیابان ولیعصر، نرسیده به میدان ونک',
                'has_delivery' => true,
                'url'          => 'https://app.mediraai.com/services/pharmacy',
            ],
            [
                'id'           => 2,
                'name'         => 'داروخانه مرکزی رازی',
                'phone'        => '021-66554433',
                'address'      => 'تهران، میدان انقلاب، ابتدای خیابان کارگر شمالی',
                'has_delivery' => true,
                'url'          => 'https://app.mediraai.com/services/pharmacy',
            ],
            [
                'id'           => 3,
                'name'         => 'داروخانه سلامت نوین',
                'phone'        => '021-22334455',
                'address'      => 'تهران، خیابان شریعتی، بالاتر از پل رومی',
                'has_delivery' => false,
                'url'          => 'https://app.mediraai.com/services/pharmacy',
            ],
        ];
    }



    /**
     * دریافت تشخیص از API خارجی و غنی‌سازی با داده‌های دیتابیس
     */
    public function diagnose(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'symptoms' => 'required|string|min:10',
            'age' => 'nullable|integer|min:1|max:120',
            'gender' => 'nullable|in:male,female',
            'medical_history' => 'nullable|string|max:1000',
        ]);

        try {

            // فراخوانی API خارجی
            $response = Http::timeout(30)
                ->post("http://185.222.163.113:8000/diagnose", $validated);

            if (!$response->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'خطا در دریافت پاسخ از سرویس تشخیص'
                ], 500);
            }

            $diagnosisData = $response->json();

            // غنی‌سازی داده با اطلاعات دیتابیس
            $enrichedData = $this->enrichDiagnosisData($diagnosisData);
            $enrichedData['user_symptoms']=$request->input('symptoms');
            $enrichedData['medical_history']=$request->input('medical_history');

            // کش کردن نتیجه برای این کاربر (اختیاری)
            if (auth()->check()) {
                $userId = auth()->id();
                $timestamp = now()->timestamp;
                $key = "diagnosis_{$userId}_{$timestamp}";

                // ذخیره داده تشخیص
                Cache::put($key, $enrichedData, now()->addDays(7));

                // ذخیره لیست کلیدها برای این کاربر
                $userKeysKey = "user_diagnosis_keys_{$userId}";
                $existingKeys = Cache::get($userKeysKey, []);
                $existingKeys[] = $key;
                Cache::put($userKeysKey, $existingKeys, now()->addDays(7));

                // لاگ برای دیباگ
                Log::info('Diagnosis cached', [
                    'key' => $key,
                    'user_id' => $userId,
                    'has_cache' => Cache::has($key)
                ]);
            }


            return response()->json([
                'success' => true,
                'data' => $enrichedData
            ]);

        } catch (\Exception $e) {
            Log::error('Diagnosis API Error', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'خطا در پردازش درخواست'
            ], 500);
        }
    }

    /**
     * غنی‌سازی داده‌های تشخیص با اطلاعات دکترها و آزمایشگاه‌ها
     */
    private function enrichDiagnosisData(array $diagnosisData,$type = 0): array
    {

        if ($type == 0)
        {
            $primarySpecialty = $diagnosisData['specialty']['primary'] ?? null;
        }
        else{
            $primarySpecialty = $diagnosisData['diagnosis']['specialty']['primary'] ?? null;
        }
        if (!$primarySpecialty) {
            return $diagnosisData;
        }
        $quiz=new QuizService();
        $form=$quiz->getFormBySpecialty($primarySpecialty);
        // دریافت تخصص از دیتابیس
        $specialty = DB::table('specialties')
            ->where('name', 'LIKE', "%{$primarySpecialty}%")
            ->orWhere('specialty_key', 'LIKE', "%{$primarySpecialty}%")
            ->first();

        if (!$specialty) {
            return $diagnosisData;
        }

        // دریافت دکترهای مرتبط با این تخصص
        $doctors = DB::table('doctor_info')
            ->join('users', 'doctor_info.user_id', '=', 'users.id')
            ->where('doctor_info.specialty_id', $specialty->id)
            ->whereNull('users.deleted_at')
            ->where('users.status', 1)
            ->where('doctor_info.status', 1)
            ->select(
                'doctor_info.id',
                'doctor_info.user_id',
                'doctor_info.name',
                'doctor_info.image_url',
                'doctor_info.rating',
                'doctor_info.visit_price',
                'doctor_info.experience',
                'doctor_info.is_vip',
                'users.email',
                'doctor_info.phone'
            )
            ->orderByDesc('doctor_info.is_vip')
            ->orderByDesc('doctor_info.rating')
            ->limit(3)
            ->get()
            ->map(function ($doctor) {
                return [
                    'id' => $doctor->user_id,
                    'name' => $doctor->name,
                    'image_url' => $doctor->image_url ? asset('storage/' . ltrim($doctor->image_url, '/')) : null,                    'rating' => (float) $doctor->rating,
                    'visit_price' => $doctor->visit_price,
                    'experience' => $doctor->experience,
                    'is_vip' => (bool) $doctor->is_vip,
                ];
            })
            ->toArray();

        // دریافت آزمایشگاه‌های مرتبط
        $labs = DB::table('medical_centers')
            ->join('service_types', 'medical_centers.service_type_id', '=', 'service_types.id')
            ->where('service_types.name', 'آزمایشگاه')
            ->where(function ($query) use ($specialty) {
                $query->where('medical_centers.specialty_id', $specialty->id)
                    ->orWhereNull('medical_centers.specialty_id');
            })
            ->select(
                'medical_centers.id',
                'medical_centers.name',
                'medical_centers.address',
                'medical_centers.phone',
                'medical_centers.rating',
                'medical_centers.image_url'
            )
            ->orderByDesc('medical_centers.rating')
            ->limit(3)
            ->get()
            ->map(function ($lab) {
                return [
                    'id' => $lab->id,
                    'name' => $lab->name,
                    'address' => $lab->address,
                    'phone' => $lab->phone,
                    'rating' => (float) $lab->rating,
                    'image_url' => $lab->image_url ? asset('storage/' . ltrim($lab->image_url, '/')) : null,                ];
            })
            ->toArray();

        // افزودن داده‌های غنی‌شده
        $diagnosisData['specialty']['specialty_id'] = $specialty->id;
        $diagnosisData['specialty']['specialty_name_fa'] = $specialty->name;
        $diagnosisData['recommended_doctors'] = $doctors;
        $diagnosisData['recommended_labs'] = $labs;
        $diagnosisData['form'] = $form;
        return $diagnosisData;
    }

    /**
     * دریافت تاریخچه تشخیص‌های کاربر
     */
    public function history(Request $request): JsonResponse
    {
        if (!$request->user()) {
            return response()->json([
                'success' => false,
                'message' => 'احراز هویت لازم است'
            ], 401);
        }
        $cacheKeys = Cache::get("user_diagnosis_keys_{$request->user()->id}", []);
        $history = [];

        foreach ($cacheKeys as $key) {
            $data = Cache::get($key);
            if ($data) {
                $history[] = $data;
            }
        }

        return response()->json([
            'success' => true,
            'data' => $history
        ]);
    }

    /**
     * دریافت دکترهای یک تخصص خاص
     */
    public function getDoctorsBySpecialty(Request $request, int $specialtyId): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:50',
            'min_rating' => 'nullable|numeric|min:0|max:5',
            'is_vip' => 'nullable|boolean',
        ]);

        $query = DB::table('doctor_info')
            ->join('users', 'doctor_info.user_id', '=', 'users.id')
            ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
            ->where('doctor_info.specialty_id', $specialtyId)
            ->select(
                'doctor_info.id',
                'doctor_info.name',
                'doctor_info.image_url',
                'doctor_info.rating',
                'doctor_info.visit_price',
                'doctor_info.experience',
                'doctor_info.is_vip',
                'doctor_info.address',
                'doctor_info.phone',
                'specialties.name as specialty_name'
            );

        if (isset($validated['min_rating'])) {
            $query->where('doctor_info.rating', '>=', $validated['min_rating']);
        }

        if (isset($validated['is_vip'])) {
            $query->where('doctor_info.is_vip', $validated['is_vip']);
        }

        $doctors = $query
            ->orderByDesc('doctor_info.is_vip')
            ->orderByDesc('doctor_info.rating')
            ->limit($validated['limit'] ?? 10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $doctors
        ]);
    }

    /**
     * دریافت آزمایشگاه‌های مرتبط با تخصص
     */
    public function getLabsBySpecialty(Request $request, int $specialtyId): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:50',
            'min_rating' => 'nullable|numeric|min:0|max:5',
        ]);

        $query = DB::table('medical_centers')
            ->join('service_types', 'medical_centers.service_type_id', '=', 'service_types.id')
            ->where('service_types.name', 'آزمایشگاه')
            ->where(function ($q) use ($specialtyId) {
                $q->where('medical_centers.specialty_id', $specialtyId)
                    ->orWhereNull('medical_centers.specialty_id');
            })
            ->select(
                'medical_centers.id',
                'medical_centers.name',
                'medical_centers.address',
                'medical_centers.phone',
                'medical_centers.rating',
                'medical_centers.image_url'
            );

        if (isset($validated['min_rating'])) {
            $query->where('medical_centers.rating', '>=', $validated['min_rating']);
        }

        $labs = $query
            ->orderByDesc('medical_centers.rating')
            ->limit($validated['limit'] ?? 10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $labs
        ]);
    }
    public function getDoctorWithSchedule(Request $request, $doctorId)
    {
        // اعتبارسنجی ورودی
        $validator = Validator::make($request->all(), [
            'start_date' => 'nullable|date|date_format:Y-m-d',
            'end_date' => 'nullable|date|date_format:Y-m-d|after_or_equal:start_date',
            'days' => 'nullable|integer|min:1|max:30'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'داده‌های ورودی نامعتبر است',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // دریافت اطلاعات دکتر
            $doctor = DB::table('doctor_info')
                ->join('users', 'doctor_info.user_id', '=', 'users.id')
                ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
                ->where('users.id', $doctorId)
                ->select(
                    'users.id',
                    'users.name',
                    'users.email',
                    'users.phone',
                    'doctor_info.specialty_id',
                    'specialties.name as specialty_name',
                    'doctor_info.visit_price',
                    'doctor_info.experience',
                    'doctor_info.address',
                    'doctor_info.rating',
                    'doctor_info.visit_count',
                    'doctor_info.image_url',
                    'doctor_info.is_vip',
                    'doctor_info.bio'
                )
                ->first();

            if (!$doctor) {
                return response()->json([
                    'success' => false,
                    'message' => 'دکتر مورد نظر یافت نشد'
                ], 404);
            }
            if (!empty($doctor->image_url)) {
                $doctor->image_url = asset('storage/' . $doctor->image_url);
            }
            // محاسبه بازه زمانی
            $startDate = $request->input('start_date', now()->format('Y-m-d'));

            if ($request->has('end_date')) {
                $endDate = $request->input('end_date');
            } else {
                $days = $request->input('days', 7);
                $endDate = now()->addDays($days)->format('Y-m-d');
            }

            // دریافت وقت‌های آزاد
            $availableSlots = DB::table('appointment_slots')
                ->select(
                    'id',
                    'slot_date',
                    'start_time',
                    'end_time',
                    'status',
                    DB::raw("DATE_FORMAT(slot_date, '%Y-%m-%d') as date_formatted"),
                    DB::raw("TIME_FORMAT(start_time, '%H:%i') as start_formatted"),
                    DB::raw("TIME_FORMAT(end_time, '%H:%i') as end_formatted"),
                    DB::raw("CONCAT(DATE_FORMAT(slot_date, '%Y-%m-%d'), ' ', TIME_FORMAT(start_time, '%H:%i')) as datetime_full")
                )
                ->where('doctor_id', $doctorId)
                ->where('slot_date', '>=', $startDate)
                ->where('slot_date', '<=', $endDate)
                ->where('status', 'available')
                ->orderBy('slot_date')
                ->orderBy('start_time')
                ->get();

            // گروه‌بندی وقت‌ها بر اساس تاریخ
            $slotsByDate = $availableSlots->groupBy('date_formatted')->map(function ($slots) {
                return $slots->map(function ($slot) {
                    return [
                        'id' => $slot->id,
                        'start_time' => $slot->start_formatted,
                        'end_time' => $slot->end_formatted,
                        'datetime' => $slot->datetime_full,
                        'status' => $slot->status
                    ];
                })->values();
            });

            // آمار وقت‌های آزاد
            $stats = [
                'total_slots' => $availableSlots->count(),
                'available_days' => $slotsByDate->count(),
                'date_range' => [
                    'start' => $startDate,
                    'end' => $endDate
                ]
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'doctor' => [
                        'id' => $doctor->id,
                        'name' => $doctor->name,
                        'email' => $doctor->email,
                        'phone' => $doctor->phone,
                        'specialty_id' => $doctor->specialty_id,
                        'specialty_name' => $doctor->specialty_name,
                        'visit_price' => $doctor->visit_price,
                        'experience' => $doctor->experience,
                        'address' => $doctor->address,
                        'rating' => $doctor->rating,
                        'visit_count' => $doctor->visit_count,
                        'image_url' => $doctor->image_url,
                        'is_vip' => (bool) $doctor->is_vip,
                        'bio' => $doctor->bio
                    ],
                    'available_slots' => $slotsByDate,
                    'stats' => $stats
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطا در دریافت اطلاعات: ' . $e->getMessage()
            ], 500);
        }
    }


    /**
     * دریافت وقت‌های آزاد یک دکتر در یک روز خاص
     */
    public function getDoctorSlotsByDate(Request $request, $doctorId)
    {
        $validator = Validator::make($request->all(), [
            'date' => 'required|date|date_format:Y-m-d'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'تاریخ نامعتبر است',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $date = $request->input('date');

            $slots = DB::table('appointment_slots')
                ->select(
                    'id',
                    'slot_date',
                    'start_time',
                    'end_time',
                    'status',
                    DB::raw("TIME_FORMAT(start_time, '%H:%i') as start_formatted"),
                    DB::raw("TIME_FORMAT(end_time, '%H:%i') as end_formatted")
                )
                ->where('doctor_id', $doctorId)
                ->where('slot_date', $date)
                ->where('status', 'available')
                ->orderBy('start_time')
                ->get();

            if ($slots->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'وقت آزادی برای این تاریخ یافت نشد'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'date' => $date,
                    'slots' => $slots->map(function ($slot) {
                        return [
                            'id' => $slot->id,
                            'start_time' => $slot->start_formatted,
                            'end_time' => $slot->end_formatted,
                            'status' => $slot->status
                        ];
                    })
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطا در دریافت وقت‌ها: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * لیست دکترها با تعداد وقت‌های آزاد
     */
    public function getDoctorsWithAvailability(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'specialty_id' => 'nullable|integer|exists:specialties,id',
            'start_date' => 'nullable|date|date_format:Y-m-d',
            'days' => 'nullable|integer|min:1|max:30'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $startDate = $request->input('start_date', now()->format('Y-m-d'));
            $days = $request->input('days', 7);
            $endDate = now()->addDays($days)->format('Y-m-d');

            $query = DB::table('doctor_info')
                ->join('users', 'doctor_info.user_id', '=', 'users.id')
                ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
                ->leftJoin('appointment_slots', function($join) use ($startDate, $endDate) {
                    $join->on('users.id', '=', 'appointment_slots.doctor_id')
                        ->where('appointment_slots.status', 'available')
                        ->whereBetween('appointment_slots.slot_date', [$startDate, $endDate]);
                })
                ->select(
                    'users.id',
                    'users.name',
                    'doctor_info.specialty',
                    'specialties.name as specialty_name',
                    'doctor_info.visit_price',
                    'doctor_info.experience',
                    'doctor_info.rating',
                    'doctor_info.image_url',
                    'doctor_info.is_vip',
                    DB::raw('COUNT(appointment_slots.id) as available_slots_count')
                )
                ->where('users.role', 'doctor')
                ->groupBy(
                    'users.id',
                    'users.name',
                    'doctor_info.specialty',
                    'specialties.name',
                    'doctor_info.visit_price',
                    'doctor_info.experience',
                    'doctor_info.rating',
                    'doctor_info.image_url',
                    'doctor_info.is_vip'
                );

            if ($request->has('specialty_id')) {
                $query->where('doctor_info.specialty_id', $request->input('specialty_id'));
            }

            $doctors = $query->orderByDesc('doctor_info.is_vip')
                ->orderByDesc('available_slots_count')
                ->orderByDesc('doctor_info.rating')
                ->get();

            return response()->json([
                'success' => true,
                'data' => [
                    'doctors' => $doctors,
                    'date_range' => [
                        'start' => $startDate,
                        'end' => $endDate
                    ]
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطا در دریافت لیست دکترها: ' . $e->getMessage()
            ], 500);
        }
    }
    public function suggestKeywords(Request $request)
    {
        $query = $request->input('q');
        if (!$query) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $keywords = DB::table('keywords')
            ->where('word', 'LIKE', '%' . $query . '%')
            ->orderBy('search_volume', 'desc')
            ->limit(5)
            ->pluck('word');

        // آپدیت کردن search_volume در پس‌زمینه (اختیاری)
        DB::table('keywords')->where('word', $query)->increment('search_volume');

        return response()->json(['success' => true, 'data' => $keywords]);
    }

    // ۲. آپدیت متد لیست پزشکان
    public function getDoctorsListV0(Request $request)
    {
        $tomorrow = now()->addDay()->format('Y-m-d');
        $searchTerm = $request->input('query');

        $query = DB::table('users')
            ->join('doctor_info', 'users.id', '=', 'doctor_info.user_id')
            ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
            ->leftJoin('appointment_slots', function($join) use ($tomorrow) {
                $join->on('users.id', '=', 'appointment_slots.doctor_id')
                    ->where('appointment_slots.status', 'available')
                    ->where('appointment_slots.slot_date', $tomorrow);
            })
            // 1. ابتدا فیلدهای اصلی را انتخاب کنید
            ->select(
                'users.id', 'users.name as firstName', 'users.gender',
                'specialties.name as specialty', 'doctor_info.visit_price',
                'doctor_info.experience', 'doctor_info.rating',
                'doctor_info.image_url as image', 'doctor_info.is_vip',
                'doctor_info.lat', 'doctor_info.lng', 'doctor_info.bio',
                'doctor_info.address', 'doctor_info.phone', 'doctor_info.visit_count',
                'doctor_info.appointments', 'doctor_info.medical_code as medicalCode',
                'doctor_info.rank', 'doctor_info.reviews', 'doctor_info.recommendation',
                DB::raw('COUNT(appointment_slots.id) as availability'),
                'doctor_info.city', 'doctor_info.province'
            );

        // 2. سپس بر اساس شرط، فیلدهای اضافی را اضافه (addSelect) کنید
        if (!empty($searchTerm)) {
            $query->leftJoin('doctor_keyword_subscriptions as dks', function($join) {
                $join->on('users.id', '=', 'dks.doctor_id')
                    ->where('dks.is_active', 1)
                    ->where('dks.expires_at', '>', now());
            })
                ->leftJoin('keywords', function($join) use ($searchTerm) {
                    $join->on('dks.keyword_id', '=', 'keywords.id')
                        ->where('keywords.word', 'LIKE', '%' . $searchTerm . '%');
                });

            // اصلاح جایگاه COALESCE و MAX
            $query->addSelect(DB::raw('COALESCE(MAX(dks.tier_level), 0) as search_rank'));

            $query->where(function($q) use ($searchTerm) {
                $q->where('users.name', 'LIKE', '%' . $searchTerm . '%')
                    ->orWhere('specialties.name', 'LIKE', '%' . $searchTerm . '%')
                    ->orWhere('keywords.word', 'LIKE', '%' . $searchTerm . '%');
            });
        } else {
            $query->addSelect(DB::raw('0 as search_rank'));
        }

        $query->where('users.role', 'doctor')
            ->whereNull('users.deleted_at')
            ->groupBy(
                'users.id', 'users.name', 'users.gender', 'specialties.name',
                'doctor_info.visit_price', 'doctor_info.experience', 'doctor_info.rating',
                'doctor_info.image_url', 'doctor_info.is_vip', 'doctor_info.lat',
                'doctor_info.lng', 'doctor_info.bio', 'doctor_info.address',
                'doctor_info.phone', 'doctor_info.visit_count', 'doctor_info.appointments',
                'doctor_info.medical_code', 'doctor_info.rank', 'doctor_info.reviews',
                'doctor_info.recommendation', 'doctor_info.city', 'doctor_info.province'
            );

        if (!empty($searchTerm)) {
            $query->orderBy('search_rank', 'desc');
        }

        $query->orderBy('doctor_info.is_vip', 'desc')
            ->orderBy('doctor_info.rating', 'desc');

        $doctors = $query->get();

        $doctorIds = $doctors->pluck('id');
        $tags = DB::table('doctor_tags')
            ->join('tags', 'doctor_tags.tag_id', '=', 'tags.id')
            ->whereIn('doctor_tags.user_id', $doctorIds)
            ->select('doctor_tags.user_id', 'tags.name')
            ->get()
            ->groupBy('user_id');

        $doctors = $doctors->map(function($doctor) use ($tags) {
            $doctor->image = asset('storage/' . $doctor->image);
            $doctor->tags = isset($tags[$doctor->id]) ? $tags[$doctor->id]->pluck('name')->toArray() : [];
            return $doctor;
        });

        return response()->json([
            'success' => true,
            'data' => $doctors
        ]);
    }


    public function getSpecialties()
    {
        return response()->json([
            'success' => true,
            'data' => DB::table('specialties')->select('id', 'name')->get()
        ]);
    }

    public function getDoctorsList(Request $request)
    {
        $now = now();
        $tomorrow = $now->copy()->addDay()->format('Y-m-d');
        $searchTerm = trim((string) $request->input('query', ''));
        $searcherIp = request()->ip();
        $userAgent = request()->userAgent();
        $searcherId = auth()->check() ? auth()->id() : null;
        $provinceId = $request->input('province');
        $cityId = $request->input('city');

        /*
         * مرحله اول: شناسایی کلمات کلیدی و دریافت "قیمت پایه نمایش" آن‌ها
         */
        $detectedKeywords = collect();
        $keywordPrices = [];
        $keywordWords = [];

        if ($searchTerm !== '') {
            // تطابق دقیق کلمه کلیدی با عبارت جستجو
            $detectedKeywords = DB::table('keywords')
                ->where('word', '=', $searchTerm)
                ->select('id', 'word', 'base_impression_tariff')
                ->get();

            $keywordPrices = $detectedKeywords->pluck('base_impression_tariff', 'id')->toArray();
            $keywordWords = $detectedKeywords->pluck('word', 'id')->toArray();
        }

        $detectedKeywordIds = $detectedKeywords->pluck('id')->all();

        $query = DB::table('users')
            ->join('doctor_info', 'users.id', '=', 'doctor_info.user_id')
            ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
            ->leftJoin('wallets', 'users.id', '=', 'wallets.user_id')
            ->leftJoin('doctor_ad_wallets as daw', 'users.id', '=', 'daw.doctor_id')
            ->leftJoin('doctor_subscriptions as ds', function ($join) use ($now) {
                $join->on('users.id', '=', 'ds.doctor_id')
                    ->where('ds.status', 1)
                    ->whereNotNull('ds.expires_at')
                    ->where('ds.expires_at', '>', $now);
            })
            ->leftJoin('doctor_plans as dp', 'ds.plan_id', '=', 'dp.id')
            ->leftJoin('appointment_slots', function ($join) use ($tomorrow) {
                $join->on('users.id', '=', 'appointment_slots.doctor_id')
                    ->where('appointment_slots.status', 'available')
                    ->where('appointment_slots.slot_date', $tomorrow);
            })
            ->select(
                'users.id',
                'users.name as firstName',
                'users.gender',
                'specialties.name as specialty',
                'doctor_info.visit_price',
                'doctor_info.experience',
                'doctor_info.rating',
                'doctor_info.image_url as image',
                'doctor_info.is_vip',
                'doctor_info.lat',
                'doctor_info.lng',
                'doctor_info.bio',
                'doctor_info.address',
                'doctor_info.phone',
                'doctor_info.visit_count',
                'doctor_info.appointments',
                'doctor_info.medical_code as medicalCode',
                'doctor_info.rank',
                'doctor_info.reviews',
                'doctor_info.recommendation',
                'doctor_info.city',
                'doctor_info.province',
                DB::raw('COUNT(DISTINCT appointment_slots.id) as availability'),
                'wallets.id as wallet_id',
                'wallets.balance as wallet_balance',
                DB::raw('COALESCE(dp.tier_level, 0) as main_plan_tier'),
            )
            ->where('users.status', 1)
            ->where('doctor_info.status', 1);

        if (!empty($detectedKeywordIds)) {
            $query
                ->leftJoin('doctor_keyword_subscriptions as dks', function ($join) use ($detectedKeywordIds, $now) {
                    $join->on('users.id', '=', 'dks.doctor_id')
                        ->where('dks.is_active', 1)
//                        ->whereNotNull('dks.expires_at')
//                        ->where('dks.expires_at', '>', $now)
                        ->whereIn('dks.keyword_id', $detectedKeywordIds);
                })
                ->leftJoin('keywords as matched_keywords', 'dks.keyword_id', '=', 'matched_keywords.id')
                ->addSelect(
                    DB::raw("
    COALESCE(MAX(CASE
        WHEN dks.keyword_id IS NOT NULL AND dp.tier_level IS NOT NULL AND COALESCE(daw.balance, 0) > 0
        THEN dp.tier_level
        ELSE 0
    END), 0) AS search_rank
"),
                    DB::raw("
                    COALESCE(MAX(CASE WHEN dks.keyword_id IS NOT NULL AND dp.multiplier IS NOT NULL THEN dp.multiplier ELSE 1 END), 1) AS plan_multiplier
                "),
                    DB::raw("
                    GROUP_CONCAT(DISTINCT matched_keywords.word ORDER BY matched_keywords.word SEPARATOR '|||') AS matched_keywords_raw
                "),
                    DB::raw("
                    GROUP_CONCAT(DISTINCT matched_keywords.id SEPARATOR ',') AS matched_keyword_ids
                ")
                );
        } else {
            $query->addSelect(
                DB::raw('0 AS search_rank'),
                DB::raw('1 AS plan_multiplier'),
                DB::raw("NULL AS matched_keywords_raw"),
                DB::raw("NULL AS matched_keyword_ids")
            );
        }

        if ($searchTerm !== '') {
            $query->where(function ($q) use ($searchTerm, $detectedKeywordIds) {
                $q->where('users.name', 'LIKE', '%' . $searchTerm . '%')
                    ->orWhere('specialties.name', 'LIKE', '%' . $searchTerm . '%');

                if (!empty($detectedKeywordIds)) {
                    $q->orWhere(function($subQ) use ($detectedKeywordIds) {
                        $subQ->whereIn('dks.keyword_id', $detectedKeywordIds)
                            ->where('daw.balance', '>', 0);
                    });
                }
            });
        }
        if (!empty($provinceId) && $provinceId !== 'all') {
            // اگر ستون province_id است: 'doctor_info.province_id'
            $query->where('users.province_id', $provinceId);
        }

        if (!empty($cityId) && $cityId !== 'all') {
            // اگر ستون city_id است: 'doctor_info.city_id'
            $query->where('users.city_id', $cityId);
        }
        $query
            ->where('users.role', 'doctor')
            ->whereNull('users.deleted_at')
            ->groupBy(
                'users.id', 'users.name', 'users.gender', 'specialties.name',
                'doctor_info.visit_price', 'doctor_info.experience', 'doctor_info.rating',
                'doctor_info.image_url', 'doctor_info.is_vip', 'doctor_info.lat',
                'doctor_info.lng', 'doctor_info.bio', 'doctor_info.address',
                'doctor_info.phone', 'doctor_info.visit_count', 'doctor_info.appointments',
                'doctor_info.medical_code', 'doctor_info.rank', 'doctor_info.reviews',
                'doctor_info.recommendation', 'doctor_info.city', 'doctor_info.province',
                'wallets.id', 'wallets.balance','dp.tier_level'
            );

        if ($searchTerm !== '') {
            $query->orderByRaw("
        CASE
            WHEN specialties.name LIKE ? AND dp.tier_level >= 3 THEN dp.tier_level
            ELSE 0
        END DESC
    ", ['%' . $searchTerm . '%']);
        }
        if (!empty($detectedKeywordIds)) {
            $query->orderByDesc('search_rank');
        }


        $query
            ->orderByDesc('doctor_info.is_vip')
            ->orderByDesc('doctor_info.rating');

        // صفحه‌بندی: ۲۵ پزشک در هر صفحه
        $doctorsPaginator = $query->paginate(25)->appends($request->query());
        $doctors = $doctorsPaginator->getCollection(); // Collection از آیتم‌های صفحه جاری

        /*
  * محاسبه هزینه، کسر از کیف پول مجازی و ثبت لاگ (Real-time Billing)
  */
        $sortedDoctors = $doctors->sortBy('id');

        DB::transaction(function () use ($sortedDoctors, $keywordPrices, $keywordWords, $searcherIp, $userAgent, $searcherId) {
            $currentTime = now();
            $targetDoctorIds = $sortedDoctors->filter(fn($d) => $d->search_rank > 0 && !empty($d->matched_keyword_ids))->pluck('id');

            if ($targetDoctorIds->isEmpty()) {
                return;
            }

            // ۲. قفل همه کیف‌پول‌ها یکجا به ترتیب ID
            $adWallets = DB::table('doctor_ad_wallets')
                ->whereIn('doctor_id', $targetDoctorIds)
                ->orderBy('doctor_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('doctor_id');
            foreach ($sortedDoctors as $doctor) {
                if ($doctor->search_rank > 0 && !empty($doctor->matched_keyword_ids)) {
                    $adWallet = $adWallets->get($doctor->id);
                    $currentBalance = $adWallet ? (float) $adWallet->balance : 0.0;
                    $keywordIds = array_unique(explode(',', $doctor->matched_keyword_ids));
                    $multiplier = (float) ($doctor->plan_multiplier ?? 1.0);

                    foreach ($keywordIds as $kId) {
                        $keywordWord = $keywordWords[$kId] ?? 'نامشخص';
                        $basePrice = (float) ($keywordPrices[$kId] ?? 0);
                        $cost = $basePrice * $multiplier;

                        if ($cost > 0) {
                            if ($adWallet && $currentBalance >= $cost) {
                                // کسر از مانده لحظه‌ای
                                $currentBalance -= $cost;

                                // ۱. ثبت لاگ مصرف (Impression)
                                $logId = DB::table('keyword_consumption_logs')->insertGetId([
                                    'doctor_id'   => $doctor->id,
                                    'keyword_id'  => $kId,
                                    'ip_address'  => $searcherIp,
                                    'user_id'     => $searcherId,
                                    'action_type' => 'impression',
                                    'cost'        => $cost,
                                    'created_at'  => $currentTime,
                                ]);

                                // ۲. ثبت تراکنش در جدول اختصاصی کیف پول مجازی تبلیغات
                                DB::table('doctor_ad_wallet_transactions')->insert([
                                    'doctor_id'     => $doctor->id,
                                    'amount'        => -$cost, // ثبت منفی به عنوان کسر هزینه
                                    'balance_after' => $currentBalance,
                                    'type'          => 3, // ۳ = کسر بابت سرچ / ایمپرشن
                                    'subject_type'  => 'keyword_consumption_log',
                                    'subject_id'    => $logId,
                                    'description'   => "کسر هزینه نمایش برای کلمه کلیدی {$keywordWord} (شناسه: {$kId})",
                                    'created_at'    => $currentTime,
                                    'updated_at'    => $currentTime,
                                ]);

                                // ۳. به‌روزرسانی موجودی کیف پول مجازی پزشک
                                DB::table('doctor_ad_wallets')
                                    ->where('doctor_id', $doctor->id)
                                    ->update([
                                        'balance'    => $currentBalance,
                                        'updated_at' => $currentTime,
                                    ]);
                            } else {
                                // در صورت نبود موجودی کافی در کیف پول مجازی -> غیرفعال‌سازی این کلمه کلیدی
                                DB::table('doctor_keyword_subscriptions')
                                    ->where('doctor_id', $doctor->id)
                                    ->where('keyword_id', $kId)
                                    ->update([
                                        'is_active'  => 0,
                                        'updated_at' => $currentTime,
                                    ]);
                            }
                        }
                    }
                }
            }
        });

        // دریافت تگ‌ها برای پزشکان صفحه جاری
        $doctorIds = $doctors->pluck('id');

        $tags = DB::table('doctor_tags')
            ->join('tags', 'doctor_tags.tag_id', '=', 'tags.id')
            ->whereIn('doctor_tags.user_id', $doctorIds)
            ->select('doctor_tags.user_id', 'tags.name')
            ->get()
            ->groupBy('user_id');

        // نگاشت نهایی داده‌ها
        $mappedDoctors = $doctors->map(function ($doctor) use ($tags) {
            $doctor->image = $doctor->image ? asset('storage/' . ltrim($doctor->image, '/')) : null;
            $doctor->tags = isset($tags[$doctor->id]) ? $tags[$doctor->id]->pluck('name')->values()->toArray() : [];
            $doctor->matched_keywords = !empty($doctor->matched_keywords_raw) ? explode('|||', $doctor->matched_keywords_raw) : [];

            // حذف فیلدهای حساس مالی
            unset($doctor->matched_keywords_raw);
            unset($doctor->matched_keyword_ids);
            unset($doctor->plan_multiplier);
            unset($doctor->wallet_id);
            unset($doctor->wallet_balance);
            unset($doctor->main_plan_tier);

            return $doctor;
        });

        // مخفی‌سازی قیمت کلمات از خروجی
        $cleanDetectedKeywords = $detectedKeywords->map(function ($kw) {
            return [
                'id'   => $kw->id,
                'word' => $kw->word
            ];
        });

        return response()->json([
            'success'           => true,
            'detected_keywords' => $cleanDetectedKeywords,
            'query'             => $searchTerm,
            'data'              => $mappedDoctors,
            'pagination'        => [
                'current_page' => $doctorsPaginator->currentPage(),
                'last_page'    => $doctorsPaginator->lastPage(),
                'per_page'     => $doctorsPaginator->perPage(),
                'total'        => $doctorsPaginator->total(),
            ],
        ]);
    }
    public function getDoctorsListV2(Request $request)
    {
        $now = now();
        $tomorrow = $now->copy()->addDay()->format('Y-m-d');
        $searchTerm = trim((string) $request->input('query', ''));
        $searcherIp = $request->ip();
        $searcherId = auth()->check() ? auth()->id() : null;
        $provinceId = $request->input('province');
        $cityId = $request->input('city');

        /*
         * مرحله اول: شناسایی کلمات کلیدی و دریافت "قیمت پایه نمایش" آن‌ها
         */
        $detectedKeywords = collect();
        $keywordPrices = [];
        $keywordWords = [];

        if ($searchTerm !== '') {
            $detectedKeywords = DB::table('keywords')
                ->where('word', '=', $searchTerm)
                ->select('id', 'word', 'base_impression_tariff')
                ->get();

            $keywordPrices = $detectedKeywords->pluck('base_impression_tariff', 'id')->toArray();
            $keywordWords = $detectedKeywords->pluck('word', 'id')->toArray();
        }

        $detectedKeywordIds = $detectedKeywords->pluck('id')->all();

        /*
         * مرحله دوم: ساخت کوئری اصلی (بدون نیاز به GROUP BY سنگین)
         */
        $query = DB::table('users')
            ->join('doctor_info', 'users.id', '=', 'doctor_info.user_id')
            ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
            ->leftJoin('doctor_ad_wallets as daw', 'users.id', '=', 'daw.doctor_id')
            ->leftJoin('doctor_subscriptions as ds', function ($join) use ($now) {
                $join->on('users.id', '=', 'ds.doctor_id')
                    ->where('ds.status', 1)
                    ->whereNotNull('ds.expires_at')
                    ->where('ds.expires_at', '>', $now);
            })
            ->leftJoin('doctor_plans as dp', 'ds.plan_id', '=', 'dp.id')
            ->select(
                'users.id',
                'users.name as firstName',
                'users.gender',
                'specialties.name as specialty',
                'doctor_info.visit_price',
                'doctor_info.experience',
                'doctor_info.rating',
                'doctor_info.image_url as image',
                'doctor_info.is_vip',
                'doctor_info.lat',
                'doctor_info.lng',
                'doctor_info.bio',
                'doctor_info.address',
                'doctor_info.phone',
                'doctor_info.visit_count',
                'doctor_info.appointments',
                'doctor_info.medical_code as medicalCode',
                'doctor_info.rank',
                'doctor_info.reviews',
                'doctor_info.recommendation',
                'doctor_info.city',
                'doctor_info.province',
                'doctor_info.is_avatar_verified'
            )
            // محاسبه تعداد نوبت‌های خالی فردا با Subquery (حذف نیاز به JOIN و GROUP BY)
            ->selectSub(function ($subQuery) use ($tomorrow) {
                $subQuery->from('appointment_slots')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('appointment_slots.doctor_id', 'users.id')
                    ->where('appointment_slots.status', 'available')
                    ->where('appointment_slots.slot_date', $tomorrow);
            }, 'availability')
            ->where('users.status', 1)
            ->where('doctor_info.status', 1)
            ->where('users.role', 'doctor')
            ->whereNull('users.deleted_at');

        // اتصال کلمات کلیدی به صورت Subquery تجمیع‌شده (تضمین ۱ رکورد به ازای هر پزشک)
        if (!empty($detectedKeywordIds)) {
            $keywordsSubquery = DB::table('doctor_keyword_subscriptions as dks')
                ->join('keywords as mk', 'dks.keyword_id', '=', 'mk.id')
                ->where('dks.is_active', 1)
                // ->whereNotNull('dks.expires_at')
                // ->where('dks.expires_at', '>', $now)
                ->whereIn('dks.keyword_id', $detectedKeywordIds)
                ->groupBy('dks.doctor_id')
                ->select(
                    'dks.doctor_id',
                    DB::raw("GROUP_CONCAT(DISTINCT mk.word ORDER BY mk.word SEPARATOR '|||') AS matched_keywords_raw"),
                    DB::raw("GROUP_CONCAT(DISTINCT mk.id SEPARATOR ',') AS matched_keyword_ids")
                );

            $query->leftJoinSub($keywordsSubquery, 'dks_agg', function ($join) {
                $join->on('users.id', '=', 'dks_agg.doctor_id');
            })->addSelect(
                DB::raw("
                CASE
                    WHEN dks_agg.doctor_id IS NOT NULL AND dp.tier_level IS NOT NULL AND COALESCE(daw.balance, 0) > 0
                    THEN dp.tier_level
                    ELSE 0
                END AS search_rank
            "),
                DB::raw("
                CASE
                    WHEN dks_agg.doctor_id IS NOT NULL AND dp.multiplier IS NOT NULL
                    THEN dp.multiplier
                    ELSE 1
                END AS plan_multiplier
            "),
                'dks_agg.matched_keywords_raw',
                'dks_agg.matched_keyword_ids'
            );
        } else {
            $query->addSelect(
                DB::raw('0 AS search_rank'),
                DB::raw('1 AS plan_multiplier'),
                DB::raw('NULL AS matched_keywords_raw'),
                DB::raw('NULL AS matched_keyword_ids')
            );
        }

        // اعمال فیلتر جستجو
        if ($searchTerm !== '') {
            $query->where(function ($q) use ($searchTerm, $detectedKeywordIds) {
                $q->where('users.name', 'LIKE', '%' . $searchTerm . '%')
                    ->orWhere('specialties.name', 'LIKE', '%' . $searchTerm . '%');

                if (!empty($detectedKeywordIds)) {
                    $q->orWhere(function ($subQ) {
                        $subQ->whereNotNull('dks_agg.doctor_id')
                            ->where('daw.balance', '>', 0);
                    });
                }
            });
        }

        if (!empty($provinceId) && $provinceId !== 'all') {
            $query->where('users.province_id', $provinceId);
        }

        if (!empty($cityId) && $cityId !== 'all') {
            $query->where('users.city_id', $cityId);
        }

        // مرتب‌سازی نتایج
        if ($searchTerm !== '') {
            $query->orderByRaw("
            CASE
                WHEN specialties.name LIKE ? AND COALESCE(dp.tier_level, 0) >= 3 THEN dp.tier_level
                ELSE 0
            END DESC
        ", ['%' . $searchTerm . '%']);
        }

        if (!empty($detectedKeywordIds)) {
            $query->orderByDesc('search_rank');
        }

        $query->orderByDesc('doctor_info.is_vip')
            ->orderByDesc('doctor_info.rating')
        ->orderBy('doctor_info.id','asc');

        // صفحه‌بندی: ۲۵ پزشک در هر صفحه
        $doctorsPaginator = $query->paginate(35)->appends($request->query());
        $doctors = $doctorsPaginator->getCollection();

        /*
         * مرحله سوم: محاسبه هزینه، کسر از کیف پول مجازی و ثبت لاگ (Real-time Billing)
         */
        $sortedDoctors = $doctors->sortBy('id');

        DB::transaction(function () use ($sortedDoctors, $keywordPrices, $keywordWords, $searcherIp, $searcherId) {
            $currentTime = now();
            $targetDoctorIds = $sortedDoctors
                ->filter(fn($d) => $d->search_rank > 0 && !empty($d->matched_keyword_ids))
                ->pluck('id');

            if ($targetDoctorIds->isEmpty()) {
                return;
            }

            // قفل کردن کیف‌پول‌ها به ترتیب ID برای جلوگیری از Deadlock
            $adWallets = DB::table('doctor_ad_wallets')
                ->whereIn('doctor_id', $targetDoctorIds)
                ->orderBy('doctor_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('doctor_id');

            $transactionsToInsert = [];

            foreach ($sortedDoctors as $doctor) {
                if ($doctor->search_rank <= 0 || empty($doctor->matched_keyword_ids)) {
                    continue;
                }

                $adWallet = $adWallets->get($doctor->id);
                $currentBalance = $adWallet ? (float) $adWallet->balance : 0.0;
                $initialBalance = $currentBalance;
                $keywordIds = array_unique(explode(',', $doctor->matched_keyword_ids));
                $multiplier = (float) ($doctor->plan_multiplier ?? 1.0);

                foreach ($keywordIds as $kId) {
                    $keywordWord = $keywordWords[$kId] ?? 'نامشخص';
                    $basePrice = (float) ($keywordPrices[$kId] ?? 0);
                    $cost = round($basePrice * $multiplier);

                    if ($cost <= 0) {
                        continue;
                    }

                    // بررسی وجود موجودی کافی
                    if ($adWallet && $currentBalance >= $cost) {
                        // جلوگیری از کسر شارژ تکراری با رفرش صفحه توسط یک کاربر/IP در ۱۵ دقیقه
                        $cacheKey = "imp_lock:{$doctor->id}:{$kId}:" . ($searcherId ?: $searcherIp);
                        if (cache()->has($cacheKey)) {
                            continue;
                        }

                        $currentBalance -= $cost;
                        cache()->put($cacheKey, true, now()->addMinutes(2));

                        // ۱. ثبت لاگ مصرف (Impression)
                        $logId = DB::table('keyword_consumption_logs')->insertGetId([
                            'doctor_id'   => $doctor->id,
                            'keyword_id'  => $kId,
                            'ip_address'  => $searcherIp,
                            'user_id'     => $searcherId,
                            'action_type' => 'impression',
                            'cost'        => $cost,
                            'created_at'  => $currentTime,
                        ]);

                        // ۲. آماده‌سازی تراکنش برای درج یکجا
                        $transactionsToInsert[] = [
                            'doctor_id'     => $doctor->id,
                            'amount'        => -$cost,
                            'balance_after' => $currentBalance,
                            'type'          => 3, // ۳ = کسر بابت سرچ / ایمپرشن
                            'subject_type'  => 'keyword_consumption_log',
                            'subject_id'    => $logId,
                            'description'   => "کسر هزینه نمایش برای کلمه کلیدی {$keywordWord} (شناسه: {$kId})",
                            'created_at'    => $currentTime,
                            'updated_at'    => $currentTime,
                        ];
                    } else {
                        // غیرفعال‌سازی کلمه کلیدی در صورت اتمام موجودی کیف پول تبلیغات
                        DB::table('doctor_keyword_subscriptions')
                            ->where('doctor_id', $doctor->id)
                            ->where('keyword_id', $kId)
                            ->update([
                                'is_active'  => 0,
                                'updated_at' => $currentTime,
                            ]);
                    }
                }

                // ۳. به‌روزرسانی موجودی کیف پول (فقط یک بار به ازای هر پزشک)
                if ($adWallet && $currentBalance !== $initialBalance) {
                    DB::table('doctor_ad_wallets')
                        ->where('doctor_id', $doctor->id)
                        ->update([
                            'balance'    => $currentBalance,
                            'updated_at' => $currentTime,
                        ]);
                }
            }

            // درج یکجای تمام تراکنش‌های مالی (Bulk Insert)
            if (!empty($transactionsToInsert)) {
                DB::table('doctor_ad_wallet_transactions')->insert($transactionsToInsert);
            }
        });

        /*
         * مرحله چهارم: دریافت تگ‌ها و آماده‌سازی خروجی
         */
        $doctorIds = $doctors->pluck('id');

        $tags = $doctorIds->isNotEmpty()
            ? DB::table('doctor_tags')
                ->join('tags', 'doctor_tags.tag_id', '=', 'tags.id')
                ->whereIn('doctor_tags.user_id', $doctorIds)
                ->select('doctor_tags.user_id', 'tags.name')
                ->get()
                ->groupBy('user_id')
            : collect();

        $mappedDoctors = $doctors->map(function ($doctor) use ($tags) {
            if ($doctor->is_avatar_verified == 1)
            {
                $doctor->image = $doctor->image ? asset('storage/' . ltrim($doctor->image, '/')) : null;

            }
            else{
                if ($doctor->gender == 1)
                {
                    $doctor->image = 'https://app.mediraai.com/gqLysliLIWKVmOqsZXUmDDw70YsfpHBPCAlj1IKs.png';
                }
                else{
                    $doctor->image = 'https://app.mediraai.com/doc-Photoroom.png';
                }
            }
            $doctor->tags = isset($tags[$doctor->id]) ? $tags[$doctor->id]->pluck('name')->values()->toArray() : [];
            $doctor->matched_keywords = !empty($doctor->matched_keywords_raw) ? explode('|||', $doctor->matched_keywords_raw) : [];

            // حذف فیلدهای حساس و داخلی
            unset(
                $doctor->matched_keywords_raw,
                $doctor->matched_keyword_ids,
                $doctor->plan_multiplier
            );

            return $doctor;
        });

        $cleanDetectedKeywords = $detectedKeywords->map(fn($kw) => [
            'id'   => $kw->id,
            'word' => $kw->word,
        ]);

        return response()->json([
            'success'           => true,
            'detected_keywords' => $cleanDetectedKeywords,
            'query'             => $searchTerm,
            'data'              => $mappedDoctors,
            'pagination'        => [
                'current_page' => $doctorsPaginator->currentPage(),
                'last_page'    => $doctorsPaginator->lastPage(),
                'per_page'     => $doctorsPaginator->perPage(),
                'total'        => $doctorsPaginator->total(),
            ],
        ]);
    }




    public function getDoctorWithScheduleV1(Request $request, $doctorId)
    {
        // اعتبارسنجی ورودی
        $validator = Validator::make($request->all(), [
            'start_date' => 'nullable|date|date_format:Y-m-d',
            'end_date'   => 'nullable|date|date_format:Y-m-d|after_or_equal:start_date',
            'days'       => 'nullable|integer|min:1|max:30'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'داده‌های ورودی نامعتبر است',
                'errors'  => $validator->errors()
            ], 422);
        }

        try {
            // دریافت شناسه کاربر فعلی (اگر لاگین باشد)
            $currentUserId = $request->user() ? $request->user()->id : null;

            // دریافت اطلاعات دکتر
            $doctor = DB::table('doctor_info')
                ->join('users', 'doctor_info.user_id', '=', 'users.id')
                ->join('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
                ->where('users.id', $doctorId)
                ->where('users.status', 1)
                ->where('doctor_info.status', 1)
                ->select(
                    'users.id', 'users.name', 'users.email', 'users.phone', 'users.gender','users.city_id',
                    'doctor_info.specialty_id', 'specialties.name as specialty_name',
                    'doctor_info.visit_price', 'doctor_info.experience', 'doctor_info.address',
                    'doctor_info.rating', 'doctor_info.visit_count', 'doctor_info.image_url',
                    'doctor_info.is_vip', 'doctor_info.bio', 'doctor_info.lat', 'doctor_info.lng',
                    'doctor_info.appointments', 'doctor_info.medical_code', 'doctor_info.rank',
                    'doctor_info.reviews', 'doctor_info.recommendation', 'doctor_info.city', 'doctor_info.province','doctor_info.is_avatar_verified'
                )
                ->first();


            if (!$doctor) {
                return response()->json([
                    'success' => false,
                    'message' => 'دکتر مورد نظر یافت نشد'
                ], 404);
            }

            $city=DB::table('cities')->where('id', $doctor->city_id)->first();
            if ($city)
            {
                $city=$city->name;
            }else{
                $city='-';
            }
            if (!empty($doctor->image_url)) {
                if ($doctor->is_avatar_verified == 1){
                    $doctor->image_url = asset('storage/' . $doctor->image_url);
                }else{
                    if ($doctor->gender == 1)
                    {
                        $doctor->image_url = 'https://app.mediraai.com/gqLysliLIWKVmOqsZXUmDDw70YsfpHBPCAlj1IKs.png';
                    }
                    else{
                        $doctor->image_url = 'https://app.mediraai.com/doc-Photoroom.png';
                    }
                }

            }
            else{
                if ($doctor->gender == 1)
                {
                    $doctor->image_url = 'https://app.mediraai.com/gqLysliLIWKVmOqsZXUmDDw70YsfpHBPCAlj1IKs.png';
                }
                else{
                    $doctor->image_url = 'https://app.mediraai.com/doc-Photoroom.png';
                }
            }

            // دریافت تگ‌های دکتر
            $tags = DB::table('doctor_tags')
                ->join('tags', 'doctor_tags.tag_id', '=', 'tags.id')
                ->where('doctor_tags.user_id', $doctorId)
                ->pluck('tags.name')
                ->toArray();

            // محاسبه بازه زمانی
            $startDate = $request->input('start_date', now()->format('Y-m-d'));
            if ($request->has('end_date')) {
                $endDate = $request->input('end_date');
            } else {
                $days = $request->input('days', 7);
                $endDate = now()->addDays($days)->format('Y-m-d');
            }

            // ۱. دریافت وقت‌های آزاد از دیتابیس
            // تاریخ و ساعت فعلی سیستم
            $today = now()->format('Y-m-d');
            $currentTime = now()->format('H:i:s');

            // ۱. دریافت وقت‌های آزاد از دیتابیس (با فیلتر نوبت‌های گذشته برای امروز)
            $availableSlots = DB::table('appointment_slots')
                ->select(
                    'id', 'slot_date', 'start_time', 'end_time', 'status',
                    DB::raw("DATE_FORMAT(slot_date, '%Y-%m-%d') as date_formatted"),
                    DB::raw("TIME_FORMAT(start_time, '%H:%i') as start_formatted"),
                    DB::raw("TIME_FORMAT(end_time, '%H:%i') as end_formatted"),
                    DB::raw("CONCAT(DATE_FORMAT(slot_date, '%Y-%m-%d'), ' ', TIME_FORMAT(start_time, '%H:%i')) as datetime_full")
                )
                ->where('doctor_id', $doctorId)
                ->where('slot_date', '>=', $startDate)
                ->where('slot_date', '<=', $endDate)
                ->where('status', 'available')
                // شرط فیلتر کردن ساعت‌های گذشته برای امروز
                ->where(function ($query) use ($today, $currentTime) {
                    $query->where('slot_date', '>', $today)
                        ->orWhere(function ($subQuery) use ($today, $currentTime) {
                            $subQuery->where('slot_date', '=', $today)
                                ->where('start_time', '>', $currentTime);
                        });
                })
                ->orderBy('slot_date')
                ->orderBy('start_time')
                ->get();


            // ۲. پردازش وضعیت نوبت‌ها بر اساس ردیس
            if ($availableSlots->isNotEmpty()) {
                $redisKeys = $availableSlots->pluck('id')->map(function ($id) {
                    return "slot:reservation:{$id}";
                })->toArray();

                $redisValues = Redis::mget($redisKeys);
                $filteredSlots = collect();

                foreach ($availableSlots as $index => $slot) {
                    // مقادیر پیش‌فرض
                    $slot->is_my_temp_reservation = false;
                    $slot->temp_order_id = null;

                    $redisValue = $redisValues[$index];

                    // اگر کلید در ردیس وجود نداشت (کاملا آزاد است)
                    if (empty($redisValue)) {
                        $filteredSlots->push($slot);
                    }
                    // اگر در حال قفل شدن اولیه بود (مقدار 'locking...')، از لیست حذف می‌شود (چون هنوز معلوم نیست مال کیست)
                    elseif ($redisValue === 'locking...') {
                        continue;
                    }
                    // اگر دیتا داشت (باید بررسی کنیم متعلق به کیست)
                    else {
                        $redisData = json_decode($redisValue, true);

                        if ($currentUserId && isset($redisData['user_id']) && $redisData['user_id'] == $currentUserId) {
                            $slot->is_my_temp_reservation = true;
                            $slot->temp_order_id = $redisData['order_id'] ?? null;

                            // محاسبه زمان انقضا (15 دقیقه بعد از زمان رزرو)
                            if (isset($redisData['reserved_at'])) {
                                $slot->expires_at = \Carbon\Carbon::parse($redisData['reserved_at'])->addMinutes(15)->toDateTimeString();
                            }

                            $filteredSlots->push($slot);
                        }
                    }
                }

                $availableSlots = $filteredSlots;
            }

            // ۳. گروه‌بندی وقت‌ها بر اساس تاریخ
            $slotsByDate = $availableSlots->groupBy('date_formatted')->map(function ($slots) {
                return $slots->map(function ($slot) {
                    return [
                        'id'                     => $slot->id,
                        'start_time'             => $slot->start_formatted,
                        'end_time'               => $slot->end_formatted,
                        'datetime'               => $slot->datetime_full,
                        'status'                 => $slot->status,
                        'is_my_temp_reservation' => $slot->is_my_temp_reservation, // فرستادن وضعیت به فرانت
                        'temp_order_id'          => $slot->temp_order_id ,         // در صورت نیاز فرانت
                         'expires_at'=>$slot->expires_at??null,
                    ];
                })->values();
            });

            $reviews = DB::table('reviews')
                ->join('users', 'reviews.user_id', '=', 'users.id')
                ->where('reviews.provider_id', $doctorId)
                ->select('reviews.id', 'users.name as user_name', 'reviews.rating', 'reviews.comment', 'reviews.created_at', 'reviews.recommendation')
                ->orderBy('reviews.created_at', 'desc')
                ->limit(50)
                ->get()
                ->map(function ($review) {
                    return [
                        'id' => $review->id,
                        'user_name' => $review->user_name,
                        'rating' => $review->rating,
                        'comment' => $review->comment,
                        'created_at' => verta($review->created_at)->format('Y/m/d H:i:s'),
                        'is_recommended' => $review->recommendation ?? false
                    ];
                })->toArray();

            $stats = [
                'total_slots'    => $availableSlots->count(),
                'available_days' => $slotsByDate->count(),
                'date_range'     => ['start' => $startDate, 'end' => $endDate]
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'doctor'          => [
                        'system_price'=>25000,
                        'id' => $doctor->id,
                        'name' => $doctor->name,
                        'visit_price' => $doctor->visit_price/10, // بهتر است این مقدار هم از دیتابیس خوانده شود
                        'rating' => $doctor->rating,
                        'image_url' => $doctor->image_url,
                        'specialty_name' => $doctor->specialty_name,
                        'medical_code'=>$doctor->medical_code,
                        'city'=>$city,
                        'address'=>$doctor->address,
                        'tags' => $tags
                    ],
                    'reviews' => $reviews ?? [],
                    'available_slots' => $slotsByDate,
                    'stats'           => $stats
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطا در دریافت اطلاعات: ' . $e->getMessage()
            ], 500);
        }
    }





}
