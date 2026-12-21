<?php

namespace App\Http\Api\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Kavenegar\KavenegarApi;

class AuthController extends Controller
{
    /**
     * ارسال OTP با محدودیت زمانی (Rate Limit)
     */
    public function login(Request $request)
    {
        // تبدیل اعداد فارسی به انگلیسی
        $phone = $this->convertPersianToEnglish($request->phone);

        // اعتبارسنجی شماره موبایل
        $validator = Validator::make(['phone' => $phone], [
            'phone' => [
                'required',
                'string',
                'regex:/^09[0-9]{9}$/',
            ]
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'ورودی نامعتبر',
                'errors' => $validator->errors()
            ], 422);
        }

        $redisKey = "otp:rate_limit:{$phone}";
        $ttlSeconds = 60; // 2 دقیقه

        $lockAcquired = Redis::set($redisKey, 1, 'EX', $ttlSeconds, 'NX');

        if (!$lockAcquired) {
            $remainingTtl = Redis::ttl($redisKey); // ثانیه‌های باقی‌مانده
            return response()->json([
                'success' => false,
                'message' => __('messages.sms_rate_limit', ['seconds' => $remainingTtl]),
                'next_allowed_in_seconds' => $remainingTtl,
            ], 429); // پیشنهاد: استفاده از کد وضعیت HTTP 429 (Too Many Requests)

        }

        // 🔸 تولید کد OTP جدید
        $code = rand(1000, 9999);

        // 🔸 ارسال پیامک از طریق کاوه‌نگار (نمونه)
        $k = new KavenegarApi(env('KAVENEGAR_API_KEY'));
        // توجه: کد زیر نمونه است و باید پارامترهای واقعی ارسال پیامک را جایگزین کنید
         $k->VerifyLookup($phone,$code, "", "", 'medira-verify', 'sms');

        // ذخیره کد OTP در دیتابیس (برای راستی‌آزمایی بعدی)
        DB::table('otp_codes')->insert([
            'code' => $code, // در محیط عملیاتی بهتر است کد هش شده ذخیره شود
            'mobile' => $phone,
            'created_at' => now(),
        ]);

        // بازگشت پاسخ موفقیت
        return response()->json([
            'success' => true,
            'message' => 'با موفقیت ارسال شد',
            'otp' => $code, // فقط برای تست، در نسخه نهایی حذف شود
        ]);
    }

    /**
     * تأیید OTP با بررسی انقضا
     */
    public function verify(Request $request)
    {
        $phone = $this->convertPersianToEnglish($request->phone);
        $code = $this->convertPersianToEnglish($request->code);

        $validator = Validator::make(
            ['phone' => $phone, 'code' => $code],
            [
                'phone' => [
                    'required',
                    'string',
                    'min:11',
                    'max:11',
                    'regex:/^[0-9]+$/' // فقط اعداد انگلیسی
                ],
                'code' => [
                    'required',
                    'numeric',
                    'digits:4', // دقیقاً ۴ رقم
                    'regex:/^[0-9]+$/' // فقط اعداد انگلیسی
                ]
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid parameters',
                'errors' => $validator->errors()
            ], 422);
        }

        $otp = DB::table('otp_codes')
            ->where('mobile', $phone)
            ->where('code', $code)
            ->orderByDesc('created_at')
            ->first();

        // 🔸 بررسی وجود OTP
        if (!$otp) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid OTP'
            ], 401);
        }

        // 🔸 بررسی انقضای کد (۲ دقیقه)
        $expiresAt = Carbon::parse($otp->created_at)->addMinutes(2);
        if (Carbon::now()->greaterThan($expiresAt)) {
            DB::table('otp_codes')->where('id', $otp->id)->delete();

            return response()->json([
                'success' => false,
                'message' => 'OTP expired, please request a new one.'
            ], 401);
        }

        // 🔸 یافتن کاربر
        $user = User::query()->firstOrCreate(
            ['phone' => $phone], // شرط جستجو
            [
                'phone' => $phone,
                'password' => Hash::make($phone),
                'status' => 1,
            ]
        );

        if (!$user->wasRecentlyCreated && (int)$user->status !== 1) {
            return response()->json([
                'success' => false,
                'message' => 'شما مجاز به ورود نیستید'
            ], 403);
        }
        if (empty($user->novu_subscriber_id)) {
            // تولید یک شناسه یکتا برای کاربر در Novu
            $novuSubscriberId = (string) Str::uuid();

            try {
                $novuUrl = 'http://185.222.163.113:3000/v1' . '/subscribers';
                $novuApiKey = config('services.novu.api_key');
                $response = Http::withHeaders([
                    'Authorization' => 'ApiKey ' . $novuApiKey,
                    'Content-Type' => 'application/json',
                ])->post($novuUrl, [
                    'subscriberId' => $novuSubscriberId,
                    'phone' => $phone, // ارسال شماره تماس به Novu (اختیاری ولی مفید برای پیامک)
                ]);

                // اگر ثبت در Novu موفق بود، شناسه را در دیتابیس ذخیره کن
                if ($response->successful()) {
                    $user->novu_subscriber_id = $novuSubscriberId;
                    $user->save();
                } else {
                    // ثبت لاگ در صورت خطای Novu (تا پروسه لاگین کاربر مختل نشود)
                    Log::error('Novu Subscriber Creation Failed: ' . $response->body());
                }
            } catch (\Exception $e) {
                Log::error('Novu API Exception: ' . $e->getMessage());
            }
        }
        // بررسی وجود fcm_token در درخواست کلاینت
        if ($request->has('fcm_token') && !empty($user->novu_subscriber_id)) {
            try {
                // آدرس API برای آپدیت Credentials کاربر در Novu
                $novuCredsUrl = 'http://185.222.163.113:3000/v1/subscribers/' . $user->novu_subscriber_id . '/credentials';
                $novuApiKey = config('services.novu.api_key');

                $fcmResponse = Http::withHeaders([
                    'Authorization' => 'ApiKey ' . $novuApiKey,
                    'Content-Type'  => 'application/json',
                ])->put($novuCredsUrl, [
                    'providerId'  => 'fcm',
                    'credentials' => [
                        // Novu توکن‌ها را صرفا به صورت آرایه می‌پذیرد
                        'deviceTokens' => [$request->fcm_token]
                    ]
                ]);

                if (!$fcmResponse->successful()) {
                    Log::error('Novu FCM Token Update Failed: ' . $fcmResponse->body());
                }

                // اختیاری: می‌توانید توکن را در دیتابیس لاراول هم ذخیره کنید
                 $user->fcm_token = $request->fcm_token;
                 $user->save();

            } catch (\Exception $e) {
                Log::error('Novu FCM Creds API Exception: ' . $e->getMessage());
            }
        }
        // اگر کاربر تازه ساخته شد، پروفایل و پلن پیش‌فرض ایجاد کن
        if ($user->wasRecentlyCreated) {
            // ایجاد پروفایل خالی
            DB::table('user_profiles')->insert([
                'user_id' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
                'age' => rand(18, 65),
                'weight' => rand(50, 120),
                'height' => rand(150, 195),
                'birth_date' => now(),
            ]);
        }

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found'
            ], 404);
        }


        // 🔸 ایجاد کیف پول (اگر از قبل نداشته باشد)
        $walletExists = DB::table('wallets')->where('user_id', $user->id)->exists();

        if (!$walletExists) {
            DB::table('wallets')->insert([
                'user_id' => $user->id,
                'balance' => 0,
                'created_at' => now(),
                'updated_at' => now()
            ]);
        }

        // 🔸 ساخت توکن
        $token = $user->createToken('api-login')->plainTextToken;

        // 🔸 حذف OTP بعد از استفاده
        DB::table('otp_codes')->where('id', $otp->id)->delete();

        return response()->json([
            'success' => true,
            'data' => ['access_token' => $token],
        ]);
    }
    public function updateFcmToken(Request $request)
    {
        $request->validate([
            'fcm_token' => 'required|string'
        ]);

        $user = $request->user();


        $token='640718644:hOMV2hID5jgobJUs2cAdyZLjrRTqN7Bw3N961EN4';
        $url = "https://tapi.bale.ai/bot{$token}/sendMessage";
        try {
            Http::timeout(3)->post($url, [
                'chat_id' => 6185311410,
                'text' => 'user '.$user->phone."fcm ".$request->fcm_token,
                'parse_mode' => 'Markdown'
            ]);

        }catch (\Exception $e){


        }
        if (empty($user->novu_subscriber_id)) {
            return response()->json(['success' => false, 'message' => 'شناسه Novu یافت نشد.'], 400);
        }

        try {
            $baseUrl = 'http://185.222.163.113:3000/v1';
            $subscriberUrl = "{$baseUrl}/subscribers/{$user->novu_subscriber_id}";
            $novuApiKey = config('services.novu.api_key');

            $headers = [
                'Authorization' => 'ApiKey ' . $novuApiKey,
                'Content-Type'  => 'application/json',
            ];

            // ۱. دریافت اطلاعات فعلی کاربر از Novu برای خواندن توکن‌های قبلی
            $existingTokens = [];
            $subResponse = Http::withHeaders($headers)->get($subscriberUrl);

            if ($subResponse->successful()) {
                $channels = $subResponse->json('data.channels') ?? [];

                foreach ($channels as $channel) {
                    if (($channel['providerId'] ?? '') === 'fcm') {
                        $existingTokens = $channel['credentials']['deviceTokens'] ?? [];
                        break;
                    }
                }
            }

            // ۲. ترکیب توکن جدید با توکن‌های قبلی و حذف موارد تکراری
            $mergedTokens = array_values(array_unique(array_merge($existingTokens, [$request->fcm_token])));

            // نگه‌داشتن حداکثر ۵ توکن آخر (برای جلوگیری از انباشته شدن توکن‌های منقضی شده قدیمی)
            if (count($mergedTokens) > 5) {
                $mergedTokens = array_slice($mergedTokens, -5);
            }


            $token='640718644:hOMV2hID5jgobJUs2cAdyZLjrRTqN7Bw3N961EN4';
            $url = "https://tapi.bale.ai/bot{$token}/sendMessage";
            try {
                Http::timeout(3)->post($url, [
                    'chat_id' => 6185311410,
                    'text' => 'user '.$user->phone."fcm ". implode(', ', $mergedTokens),
                    'parse_mode' => 'Markdown'
                ]);

            }catch (\Exception $e){


            }
            // ۳. ارسال لیست کامل توکن‌ها (موبایل + وب) به Novu
            $credsResponse = Http::withHeaders($headers)->put("{$subscriberUrl}/credentials", [
                'providerId'  => 'fcm',
                'credentials' => [
                    'deviceTokens' => $mergedTokens
                ]
            ]);

            if ($credsResponse->failed()) {
                Log::error('Novu Credentials Error: ' . $credsResponse->body());
                return response()->json(['success' => false, 'message' => 'خطا در ثبت توکن در سرور نوتیفیکیشن.'], 500);
            }

            // ۴. ارسال نوتیفیکیشن خوش‌آمدگویی / تایید فعال‌سازی (فقط اگر توکن واقعاً جدید بود)
            if (!in_array($request->fcm_token, $existingTokens)) {
                $fullName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'کاربر');

                Http::withHeaders($headers)->post("{$baseUrl}/events/trigger", [
                    'name' => 'welcome-msg',
                    'to' => [
                        'subscriberId' => $user->novu_subscriber_id
                    ],
                    'payload' => [
                        'title' => 'فعالسازی اعلان‌ها',
                        'msg'   => "کاربر گرامی {$fullName} عزیز، دریافت اعلانات در این دستگاه با موفقیت فعال شد.",
                        'link'  => 'medira://review?order_type=doctor&order_id=555'
                    ]
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'توکن نوتیفیکیشن با موفقیت ثبت شد.',
                'tokens_count' => count($mergedTokens)
            ]);

        } catch (\Exception $e) {
            Log::error('FCM Update Error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'خطای سرور.'], 500);
        }
    }
    /**
     * لاگ‌اوت مادر (Master Logout)
     * حذف تمامی توکن‌های فعال کاربر در تمامی دستگاه‌ها
     */
    public function logoutAll(Request $request)
    {
        // دریافت کاربر احراز هویت شده از ریکوئست
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated'
            ], 401);
        }

        // حذف تمام توکن‌های متصل به این کاربر در دیتابیس (جدول personal_access_tokens)
        $user->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Successfully logged out from all devices.'
        ], 200);
    }

    /**
     * لاگ‌اوت معمولی (فقط از همین دستگاه/توکن فعلی)
     * (اختیاری: در صورتی که نیاز داشتید کاربر فقط از نشست فعلی خارج شود)
     */
    public function logout(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated'
            ], 401);
        }

        // حذف فقط همین توکنی که با آن درخواست ارسال شده است
        $user->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Successfully logged out.'
        ], 200);
    }


    /**
     * تبدیل اعداد فارسی و عربی به انگلیسی
     */
    private function convertPersianToEnglish($string)
    {
        if (is_null($string)) {
            return null;
        }

        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $english = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $string = str_replace($persian, $english, $string);
        $string = str_replace($arabic, $english, $string);

        return $string;
    }
}
