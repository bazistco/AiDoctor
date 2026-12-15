<?php

namespace App\Http\Controllers\Api\Owner\Beauty;

use App\Services\Payment\OrderService;
use App\Services\Payment\PaymentService;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

}
