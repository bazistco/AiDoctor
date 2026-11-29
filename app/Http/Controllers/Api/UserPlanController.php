<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payment\OrderService;
use App\Services\Payment\PaymentService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserPlanController extends Controller
{
    /**
     * دریافت وضعیت اشتراک فعلی و روزهای باقی‌مانده برای سایدبار
     */
    public function sidebarSubscription(Request $request)
    {
        $userId = $request->user()->id;
        $now = now();

        $activePlan = DB::table('user_plans')
            ->join('subscription_plans', 'user_plans.plan_id', '=', 'subscription_plans.id')
            ->where('user_plans.user_id', $userId)
            ->where('user_plans.is_active', 1)
            ->where(function ($query) use ($now) {
                $query->whereNull('user_plans.end_date')
                    ->orWhere('user_plans.end_date', '>', $now);
            })
            ->orderByDesc('user_plans.id')
            ->select(
                'user_plans.id',
                'user_plans.plan_id',
                'user_plans.start_date',
                'user_plans.end_date',
                'subscription_plans.name as plan_name',
                'subscription_plans.slug',
                'subscription_plans.duration_days'
            )
            ->first();

        if (!$activePlan) {
            $basicPlan = DB::table('subscription_plans')
                ->where('slug', 'basic')
                ->where('status', 1)
                ->first();

            return response()->json([
                'success' => true,
                'data'    => [
                    'has_active_plan' => false,
                    'plan_id'         => $basicPlan->id ?? 1,
                    'plan_name'       => $basicPlan->name ?? 'پلن پایه',
                    'slug'            => $basicPlan->slug ?? 'basic',
                    'days_remaining'  => null,
                    'is_unlimited'    => false,
                    'end_date'        => null,
                ],
            ]);
        }

        $daysRemaining = null;
        $isUnlimited = is_null($activePlan->end_date);

        if (!$isUnlimited) {
            $endDate = \Carbon\Carbon::parse($activePlan->end_date);
            $daysRemaining = max(0, (int) $now->diffInDays($endDate, false));
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'has_active_plan' => true,
                'plan_id'         => $activePlan->plan_id,
                'plan_name'       => $activePlan->plan_name,
                'slug'            => $activePlan->slug,
                'days_remaining'  => $daysRemaining,
                'is_unlimited'    => $isUnlimited,
                'end_date'        => $activePlan->end_date,
            ],
        ]);
    }
    /**
     * ۱. دریافت لیست پلن‌های قابل خرید
     */
    public function getPlans()
    {
        $plans = DB::table('subscription_plans')
            ->where('status', 1)
            ->get()
            ->transform(function ($plan) {
                // تبدیل ریال به تومان
                $plan->price = (int) ($plan->price / 10);

                // تبدیل JSON ذخیره شده به آرایه PHP (در صورت خالی بودن یا نال بودن، آرایه خالی برمی‌گرداند)
                if (isset($plan->features) && is_string($plan->features)) {
                    $plan->features = json_decode($plan->features, true) ?: [];
                } else {
                    $plan->features = is_array($plan->features) ? $plan->features : [];
                }

                return $plan;
            });
        return response()->json([
            'success' => true,
            'data'    => $plans
        ]);
    }

    /**
     * ۲. وضعیت پلن فعلی کاربر
     */
    public function currentPlan(Request $request)
    {
        $userId = $request->user()->id;

        $userPlan = DB::table('user_plans')
            ->join('subscription_plans', 'user_plans.plan_id', '=', 'subscription_plans.id')
            ->where('user_plans.user_id', $userId)
            ->where('user_plans.is_active', 1)
            ->where(function($query) {
                $query->whereNull('user_plans.end_date')
                    ->orWhere('user_plans.end_date', '>', now());
            })
            ->select('user_plans.*', 'subscription_plans.name as plan_name', 'subscription_plans.slug')
            ->first();

        return response()->json([
            'success' => true,
            'data' => $userPlan ? $userPlan : null,
            'message' => $userPlan ? 'پلن فعال یافت شد' : 'شما پلن فعالی ندارید'
        ]);
    }

    /**
     * ۳. ایجاد درخواست خرید پلن و انتقال به درگاه
     */
    /**
     * شبیه‌سازی استعلام کد تخفیف (بعداً اینجا را با فراخوانی وب‌سرویس خارجی جایگزین کنید)
     * ورودی و خروجی مبالغ این متد به ریال است.
     */
    private function evaluateDiscount(?string $rawCode, int $grossAmountRial): array
    {
        $code = strtoupper(trim((string) $rawCode));

        if ($code === '') {
            return [
                'valid'           => false,
                'message'         => 'کد تخفیف وارد نشده است.',
                'code'            => null,
                'discount_amount' => 0,
                'final_amount'    => $grossAmountRial,
                'discount_ref'    => null,
                'meta'            => null,
            ];
        }

        // شبیه‌سازی موقت کد MED50OFF (۵۰ درصد تخفیف)
        if ($code === 'MED50OFF') {
            $percent = 50;
            $discountAmount = (int) floor($grossAmountRial * ($percent / 100));
            $finalAmount = max(0, $grossAmountRial - $discountAmount);

            return [
                'valid'           => true,
                'message'         => 'کد تخفیف ۵۰ درصدی با موفقیت اعمال شد.',
                'code'            => $code,
                'discount_amount' => $discountAmount,
                'final_amount'    => $finalAmount,
                'discount_ref'    => 'MOCK-' . $code,
                'meta'            => [
                    'source'  => 'mock',
                    'type'    => 'percent',
                    'percent' => $percent,
                ],
            ];
        }

        return [
            'valid'           => false,
            'message'         => 'کد تخفیف وارد شده معتبر نیست یا منقضی شده است.',
            'code'            => $code,
            'discount_amount' => 0,
            'final_amount'    => $grossAmountRial,
            'discount_ref'    => null,
            'meta'            => null,
        ];
    }

    /**
     * استعلام کد تخفیف پیش از پرداخت (مبالغ برگشتی به تومان برای نمایش در فرانت)
     */
    public function checkDiscount(Request $request)
    {
        $request->validate([
            'plan_id'       => 'required|integer|exists:subscription_plans,id',
            'discount_code' => 'required|string|max:64',
        ]);

        $plan = DB::table('subscription_plans')
            ->where('id', $request->plan_id)
            ->where('status', 1)
            ->first();

        if (! $plan) {
            return response()->json([
                'success' => false,
                'message' => 'پلن انتخابی نامعتبر یا غیرفعال است.',
            ], 404);
        }

        $grossAmountRial = (int) $plan->price;

        if ($grossAmountRial <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'امکان اعمال کد تخفیف روی پلن رایگان وجود ندارد.',
            ], 422);
        }

        $result = $this->evaluateDiscount($request->input('discount_code'), $grossAmountRial);

        if (! $result['valid']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => [
                'code'            => $result['code'],
                'original_price'  => (int) ($grossAmountRial / 10),           // تومان
                'discount_amount' => (int) ($result['discount_amount'] / 10), // تومان
                'final_price'     => (int) ($result['final_amount'] / 10),    // تومان
            ],
        ]);
    }

    /**
     * ۳. ایجاد درخواست خرید پلن (با پشتیبانی از کد تخفیف) و انتقال به درگاه
     */
    public function purchasePlan(Request $request, OrderService $orderService, PaymentService $paymentService)
    {
        $request->validate([
            'plan_id'       => 'required|integer|exists:subscription_plans,id',
            'gateway'       => 'nullable|string|in:saman,zarinpal',
            'discount_code' => 'nullable|string|max:64',
        ]);

        $userId = $request->user()->id;
        $gateway = $request->input('gateway', 'saman');
        $rawDiscountCode = trim((string) $request->input('discount_code', ''));

        $plan = DB::table('subscription_plans')
            ->where('id', $request->plan_id)
            ->where('status', 1)
            ->first();

        if (! $plan) {
            return response()->json(['success' => false, 'message' => 'پلن انتخابی نامعتبر یا غیرفعال است.'], 404);
        }

        $grossAmount = (int) $plan->price; // ریال
        $finalAmount = $grossAmount;
        $discountCode = null;
        $discountAmount = 0;
        $discountRef = null;
        $discountMeta = null;

        // اعتبارسنجی مجدد کد تخفیف در سمت سرور (عدم اعتماد به مبلغ فرانت)
        if ($rawDiscountCode !== '') {
            $discountCheck = $this->evaluateDiscount($rawDiscountCode, $grossAmount);

            if (! $discountCheck['valid']) {
                return response()->json([
                    'success' => false,
                    'message' => $discountCheck['message'],
                ], 422);
            }

            $discountCode   = $discountCheck['code'];
            $discountAmount = $discountCheck['discount_amount'];
            $finalAmount    = $discountCheck['final_amount'];
            $discountRef    = $discountCheck['discount_ref'];
            $discountMeta   = $discountCheck['meta'];
        }

        DB::beginTransaction();
        try {
            // ثبت پیش‌فاکتور در تاریخچه با مبلغ نهایی قابل پرداخت
            $historyId = DB::table('plan_history')->insertGetId([
                'user_id'        => $userId,
                'plan_id'        => $plan->id,
                'paid_price'     => $finalAmount,
                'payment_status' => 0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            $description = "خرید اشتراک - پلن {$plan->name}";
            if ($discountCode) {
                $description .= " (کد تخفیف: {$discountCode})";
            }

            // استفاده از متد اختصاصی پلن‌ها بدون تغییر در createOrReuse
            $orderResult = $orderService->createPlanOrder(
                userId: $userId,
                reasonId: 9,
                reasonRef: $historyId,
                grossAmount: $grossAmount,
                finalAmount: $finalAmount,
                discountCode: $discountCode,
                discountAmount: $discountAmount,
                discountRef: $discountRef,
                discountMeta: $discountMeta,
                description: $description
            );

            DB::table('plan_history')->where('id', $historyId)->update([
                'transaction_id' => $orderResult['order_id'],
            ]);

            $callbackUrl = 'https://mediraai.com/api/pg/call_back';

            $paymentResult = $paymentService->initiate(
                orderId: $orderResult['order_id'],
                userId: $userId,
                callbackUrl: $callbackUrl
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'در حال انتقال به درگاه پرداخت...',
                'data' => [
                    'order_id'    => $orderResult['order_id'],
                    'payment_url' => $paymentResult['payment_url'],
                ],
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'خطا در ایجاد فاکتور: ' . $e->getMessage()], 500);
        }
    }
    /**
     * ۴. تاریخچه خریدهای موفق
     */
    public function getHistory(Request $request)
    {
        $userId = $request->user()->id;

        $history = DB::table('plan_history')
            ->join('subscription_plans', 'plan_history.plan_id', '=', 'subscription_plans.id')
            ->where('plan_history.user_id', $userId)
            ->select(
                'plan_history.id',
                DB::raw('FLOOR(plan_history.paid_price / 10) as paid_price'),                'plan_history.payment_status',
                'plan_history.created_at',
                'subscription_plans.name as plan_name',
                'subscription_plans.duration_days'
            )
            ->orderBy('plan_history.created_at', 'desc')
            ->get();

        return response()->json(['success' => true, 'data' => $history]);
    }
}
