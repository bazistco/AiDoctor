<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Services\FinancialService;
use App\Services\Payment\Gateways\SamanGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * لایه پرداخت — اورکستراتور
 *
 * مسئولیت: هماهنگی بین OrderService، SamanGateway، FinancialService
 * هیچ call مستقیمی به API سامان ندارد.
 */
class PaymentService
{
    // وضعیت‌های payments
    public const PAY_PENDING  = 1;
    public const PAY_PAID     = 2;
    public const PAY_FAILED   = 3;
    public const PAY_REFUNDED = 4;

    // حداکثر تعداد کالبک مجاز (flood protection)
    private const MAX_CALLBACKS = 5;

    public function __construct(
        private readonly OrderService    $orderService,
        private readonly SamanGateway   $gateway,
        private readonly FinancialService $financialService,
    ) {}

    // ═══════════════════════════════════════════════════════════════
    // مرحله ۱ — ثبت رکورد payment و دریافت توکن
    // ═══════════════════════════════════════════════════════════════

    /**
     * @return array{payment_id: int, payment_url: string, res_num: string}
     * @throws RuntimeException
     */
    public function initiate(
        int     $orderId,
        int     $userId,
        string  $callbackUrl,
        ?string $cellNumber = null,
    ): array {
        $order = DB::table('orders')
            ->where('id',      $orderId)
            ->where('user_id', $userId)
            ->first();

        if (! $order) {
            throw new RuntimeException("سفارش #{$orderId} یافت نشد.");
        }

        if ((int) $order->status !== OrderService::STATUS_PENDING) {
            throw new RuntimeException("سفارش #{$orderId} قابل پرداخت نیست.");
        }

        // بررسی payment pending قبلی برای همین order (idempotency)
        $existing = DB::table('payments')
            ->where('order_id', $orderId)
            ->where('status',   self::PAY_PENDING)
            ->whereNotNull('authority')
            ->where('token_expires_at', '>', now())
            ->first();

        if ($existing && (int) $existing->amount !== (int) $order->amount) {
            $this->markFailed((int) $existing->id, 'مبلغ سفارش تغییر کرد؛ پرداخت قبلی باطل شد.');
            $existing = null;
        }
        if ($existing) {
            return [
                'token' => $existing->token,
                'payment_id'  => (int) $existing->id,
                'payment_url' => "https://mediraai.com/pg?token={$existing->token}" ,
                'res_num'     => (string) $existing->authority,
            ];
        }

        $resNum = $this->generateResNum($orderId);

        // ثبت رکورد payment
        $paymentId = DB::table('payments')->insertGetId([
            'user_id'    => $userId,
            'order_id'   => $orderId,
            'reason_id'  => $order->reason_id,
            'reason_ref' => $order->reason_ref,
            'amount'     => $order->amount,
            'gateway'    => 'saman',
            'status'     => self::PAY_PENDING,
            'authority'  => $resNum,   // authority = res_num در سامان
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $result = $this->gateway->requestToken(
                amount:      (int) $order->amount,
                resNum:      $resNum,
                callbackUrl: $callbackUrl,
                cellNumber:  $cellNumber,
            );

            DB::table('payments')->where('id', $paymentId)->update([
                'token'           => $result['token'],
                'token_expires_at' => now()->addMinutes(
                    (int) config('payment.saman.token_expiry_min', 20)
                ),
                'updated_at' => now(),
            ]);

            $this->logGateway($paymentId, 'token_request', compact('resNum'), $result['raw']);

            return [
                'token' => $result['token'],
                'payment_id'  => $paymentId,
                'payment_url' => "https://mediraai.com/pg?token={$result['token']}",
                'res_num'     => $resNum,
            ];

        } catch (\Throwable $e) {
            $this->markFailed($paymentId, $e->getMessage());
            Log::error('[PaymentService] Token failed', [
                'payment_id' => $paymentId,
                'order_id'   => $orderId,
                'error'      => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // مرحله ۲ — پردازش کالبک
    // ═══════════════════════════════════════════════════════════════

    /**
     * @param  array<string, mixed> $payload   پارامترهای POST از سامان
     * @return array{success: bool, ref_num?: string, payment_id?: int, error?: string}
     */
    public function handleCallback(array $payload): array
    {
        $resNum = (string) ($payload['ResNum'] ?? '');
        $state  = (string) ($payload['State']  ?? '');
        $refNum = (string) ($payload['RefNum'] ?? '');

        if ($resNum === '') {
            Log::warning('[PaymentService][CB] Missing ResNum', ['payload' => $payload]);
            return ['success' => false, 'error' => 'missing_res_num'];
        }

        $payment = DB::table('payments')
            ->where('authority', $resNum)
            ->first();

        if (! $payment) {
            Log::error('[PaymentService][CB] Not found', ['res_num' => $resNum]);
            return ['success' => false, 'error' => 'payment_not_found'];
        }

        $paymentId = (int) $payment->id;

        // ۱. Flood protection
        if ((int) $payment->callback_count >= self::MAX_CALLBACKS) {
            Log::warning('[PaymentService][CB] Flood detected', ['payment_id' => $paymentId]);
            return ['success' => false, 'error' => 'too_many_callbacks'];
        }

        DB::table('payments')
            ->where('id', $paymentId)
            ->increment('callback_count');

        // ثبت کالبک خام
        $this->logCallback($paymentId, $resNum, $refNum, $payload);

        // ۲. Idempotency — اگر قبلاً موفق شده باشد
        if ((int) $payment->status === self::PAY_PAID) {
            return ['success' => true, 'ref_num' => $payment->ref_num, 'payment_id' => $paymentId];
        }

        // ۳. پرداخت ناموفق در درگاه
        if (! $this->gateway->isCallbackSuccessful($state)) {
            $reason = $this->gateway->describeState($state);
            $this->markFailed($paymentId, $reason);

            // تغییر وضعیت سفارش به FAILED
            DB::table('orders')
                ->where('id', $payment->order_id)
                ->where('status', OrderService::STATUS_PENDING)
                ->update([
                    'status'      => OrderService::STATUS_FAILED,
                    'cancelled_at' => now(),
                    'updated_at'  => now(),
                ]);

            // آزادسازی قفل ردیس نوبت در صورت پرداخت ناموفق
            $order = DB::table('orders')->where('id', $payment->order_id)->first();
            if ($order && (int) $order->reason_id === 1 && !empty($order->reason_ref)) {
                Redis::del("slot:reservation:{$order->reason_ref}");
                DB::table('appointment_slots')
                    ->where('id', $order->reason_ref)
                    ->where('status', '!=', 'booked') // دست نزدن به نوبت‌های رزرو قطعی
                    ->update([
                        'patient_id'   => null,
                        'updated_at'   => now()
                    ]);
            }

            if ( $order &&(int) $order->reason_id === 5 && !empty($order->reason_ref)) {
                $labRequestId = (int) $order->reason_ref;

                DB::table('users_labs_requests')
                    ->where('id', $labRequestId)
                    ->whereIn('status', [0, 1])
                    ->update([
                        'status' => 6,
                        'updated_at' => now(),
                    ]);
            }
            if ($order && (int) $order->reason_id === 6 && !empty($order->reason_ref)) {
                $pharmacyReqId = (int) $order->reason_ref;

                DB::table('users_pharmacy_requests')
                    ->where('id', $pharmacyReqId)
                    ->update([
                        'status' => 7,
                        'updated_at' => now()
                    ]);
            }

            if ($order && (int) $order->reason_id === 4 && !empty($order->reason_ref)) {
                $medicalRequestId = (int) $order->reason_ref;

                DB::table('user_medical_center_requests')
                    ->where('id', $medicalRequestId)
                    ->whereIn('status', [0]) // 0 یا 1 بسته به اینکه در زمان ساخت چه وضعیتی گذاشتید
                    ->update([
                        'status' => 5, // فرض بر اینکه 5 یعنی لغوشده (Cancelled)
                        'updated_at' => now()
                    ]);
            }
            if ($order && (int) $order->reason_id === 10 && !empty($order->reason_ref)) {
                $beautyRequestId = (int) $order->reason_ref;

                DB::transaction(function () use ($beautyRequestId) {
                    $beautyReq = DB::table('users_beauty_requests')
                        ->where('id', $beautyRequestId)
                        ->whereIn('status', [0, 1])
                        ->lockForUpdate()
                        ->first();

                    if ($beautyReq) {
                        DB::table('users_beauty_requests')
                            ->where('id', $beautyRequestId)
                            ->update([
                                'status'     => 6,
                                'updated_at' => now(),
                            ]);

                        if (!empty($beautyReq->slot_id)) {
                            DB::table('beauty_clinic_slots')
                                ->where('id', $beautyReq->slot_id)
                                ->where('booked_count', '>', 0)
                                ->decrement('booked_count');
                        }
                    }
                });
            }
            $this->logGateway($paymentId, 'callback_failed', $payload, ['state' => $state]);
            return ['success' => false, 'error' => $reason, 'payment_id' => $paymentId];
        }

        // ۴. Verify + Finalize در یک تراکنش اتمیک
        DB::beginTransaction();

        try {
            $paymentId = (int) $payment->id;
            $slotId    = null;
            $chatRoomId = null;
            $walletId = null;
            $subscriptionId = null;
            $labRequestId   = null;

            // قفل ردیف payment برای جلوگیری از Race Condition
            $locked = DB::table('payments')
                ->where('id', $paymentId)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                DB::rollBack();
                return ['success' => false, 'error' => 'payment_not_found_after_lock', 'payment_id' => $paymentId];
            }

            // بررسی مجدد بعد از قفل دیتابیس
            if ((int) $locked->status === self::PAY_PAID) {
                DB::rollBack(); // وضعیت تغییر نکرده، نیاز به کامیت نیست
                return ['success' => true, 'ref_num' => $locked->ref_num, 'payment_id' => $paymentId];
            }

            // دریافت اطلاعات سفارش متناظر
            $order = DB::table('orders')->where('id', $locked->order_id)->first();
            if (! $order) {
                $this->markFailed($paymentId, 'سفارش یافت نشد.');
                DB::commit(); // آپدیت‌های انجام شده توسط markFailed را ذخیره می‌کنیم
                return ['success' => false, 'error' => 'order_not_found', 'payment_id' => $paymentId];
            }

            // ─────────────────────────────────────────────────────────────
            // بررسی وضعیت نوبت قبل از Verify (برای سفارش‌های نوبت‌دهی)
            // ─────────────────────────────────────────────────────────────
            if ((int) $order->reason_id === 1 && !empty($order->reason_ref)) {
                $slotId = (int) $order->reason_ref;

                // قفل ردیف اسلات برای جلوگیری از دسترسی همزمان دو درخواست کالبک
                $slot = DB::table('appointment_slots')
                    ->where('id', $slotId)
                    ->where('status', '!=', 'booked')
                    ->where('patient_id', $order->user_id)
                    ->lockForUpdate()
                    ->first();

                $failure = match (true) {
                    ! $slot => [
                        'error_code' => 'slot_not_found',
                        'log_event'  => 'verify_aborted_slot_not_found',
                        'log_msg'    => '[PaymentService] Verify aborted: slot not found',
                        'message'    => 'نوبت انتخابی یافت نشد یا حذف شده است و امکان تکمیل پرداخت وجود ندارد.',
                    ],
                    $slot->status === 'booked' => [
                        'error_code' => 'slot_already_booked',
                        'log_event'  => 'verify_aborted_slot_already_booked',
                        'log_msg'    => '[PaymentService] Verify aborted: slot already booked',
                        'message'    => 'نوبت انتخابی قبلاً رزرو شده است و امکان تکمیل پرداخت وجود ندارد.',
                    ],
                    $slot->patient_id === null || (int) $slot->patient_id !== (int) $order->user_id => [
                        'error_code' => 'slot_ownership_mismatch',
                        'log_event'  => 'verify_aborted_slot_ownership_mismatch',
                        'log_msg'    => '[PaymentService] Verify aborted: slot reserved by another user or reservation expired',
                        'message'    => 'مهلت نگهداری نوبت به پایان رسیده یا این نوبت توسط کاربر دیگری رزرو شده است و امکان تکمیل پرداخت وجود ندارد.',
                    ],
                    default => null,
                };

                if ($failure !== null) {
                    // ۱. ثبت خطای پرداخت با پیام اختصاصی
                    $this->markFailed($paymentId, $failure['message']);

                    // ۲. لغو سفارش
                    DB::table('orders')
                        ->where('id', $order->id)
                        ->where('status', OrderService::STATUS_PENDING)
                        ->update([
                            'status'       => OrderService::STATUS_FAILED,
                            'cancelled_at' => now(),
                            'updated_at'   => now(),
                        ]);

                    // ۳. پاکسازی قفل ردیس (نکته مهم پایین را درباره این خط بخوانید)
                    if ($slot && (int) $slot->patient_id === (int) $order->user_id) {
                        Redis::del("slot:reservation:{$slotId}");
                    }

                    // ۴. ثبت لاگ درگاه با عنوان اختصاصی
                    $this->logGateway($paymentId, $failure['log_event'], $payload, [
                        'slot_id'          => $slotId,
                        'slot_status'      => $slot?->status ?? 'not_found',
                        'slot_patient_id'  => $slot?->patient_id,
                        'order_user_id'    => $order->user_id,
                    ]);

                    // ۵. ثبت لاگ سیستمی با جزئیات دقیق علت رد شدن
                    Log::warning($failure['log_msg'], [
                        'payment_id'      => $paymentId,
                        'order_id'        => $order->id,
                        'slot_id'         => $slotId,
                        'slot_status'     => $slot?->status,
                        'slot_patient_id' => $slot?->patient_id,
                        'order_user_id'   => $order->user_id,
                    ]);

                    DB::commit(); // قطعی کردن تغییر وضعیت پرداخت و سفارش به ناموفق
                    return [
                        'success'    => false,
                        'error'      => $failure['error_code'],
                        'message'    => $failure['message'], // اضافه شده برای نمایش راحت‌تر در کنترلر/فرانت
                        'payment_id' => $paymentId,
                    ];
                }
            }
// دلیل 2 = شارژ کیف پول
            if ((int) $order->reason_id === 2 && !empty($order->reason_ref)) {
                $walletId = (int) $order->reason_ref;
                // اینجا نیاز به قفل خاصی قبل از Verify نیست
            }
            if ((int) $order->reason_id === 3 && !empty($order->reason_ref)) {
                $chatRoomId = (int) $order->reason_ref;
            }
            if ((int) $order->reason_id === 7 && !empty($order->reason_ref)) {
                $historyId = (int) $order->reason_ref;
            }

            // (5) آزمایشگاه: باید شماره صف را همینجا (قبل verify) به صورت اتمیک رزرو کنیم
            // هدف: اگر ظرفیت پر شده -> verify نزنیم، سفارش/درخواست را کنسل کنیم
            if ((int) $order->reason_id === 5 && !empty($order->reason_ref)) {
                $labRequestId = (int) $order->reason_ref;

                try {
                    // این متد را باید شما اضافه کنید (نمونه‌اش در پیام قبلی دادم)
                    // - lockForUpdate روی users_labs_requests
                    // - خواندن rules از redis
                    // - چک active day / shift active / محدودیت ۱ ساعت
                    // - max(daily_queue_number)+1 با lockForUpdate
                    // - چک capacity
                    // - update users_labs_requests.daily_queue_number
                    $this->assignLabQueueNumberOrFail($labRequestId);
                } catch (\Throwable $e) {
                    $reason = $e->getMessage();

                    $this->markFailed($paymentId, $reason);

                    DB::table('orders')
                        ->where('id', $order->id)
                        ->where('status', OrderService::STATUS_PENDING)
                        ->update([
                            'status'       => OrderService::STATUS_FAILED,
                            'cancelled_at' => now(),
                            'updated_at'   => now(),
                        ]);

                    DB::table('users_labs_requests')
                        ->where('id', $labRequestId)
                        ->whereIn('status', [0, 1])
                        ->update([
                            'status'     => 6, // cancelled
                            'updated_at' => now(),
                        ]);

                    $this->logGateway($paymentId, 'verify_aborted_lab_capacity_or_shift', [
                        'lab_request_id' => $labRequestId,
                        'reason'         => $reason,
                    ], $payload);

                    DB::commit();

                    return [
                        'success'    => false,
                        'error'      => 'lab_capacity_full_or_shift_closed',
                        'payment_id' => $paymentId,
                    ];
                }
            }

            // (10) کلینیک زیبایی: بررسی معتبر و منقضی نبودن درخواست قبل از Verify
            if ((int) $order->reason_id === 10 && !empty($order->reason_ref)) {
                $beautyRequestId = (int) $order->reason_ref;

                $beautyReq = DB::table('users_beauty_requests')
                    ->where('id', $beautyRequestId)
                    ->where('user_id', $order->user_id)
                    ->lockForUpdate()
                    ->first();

                if (! $beautyReq || ! in_array((int) $beautyReq->status, [0, 1], true)) {
                    $reason = 'درخواست کلینیک زیبایی منقضی یا لغو شده است و امکان تکمیل پرداخت وجود ندارد.';

                    $this->markFailed($paymentId, $reason);

                    DB::table('orders')
                        ->where('id', $order->id)
                        ->where('status', OrderService::STATUS_PENDING)
                        ->update([
                            'status'       => OrderService::STATUS_FAILED,
                            'cancelled_at' => now(),
                            'updated_at'   => now(),
                        ]);

                    $this->logGateway($paymentId, 'verify_aborted_beauty_request_invalid', [
                        'beauty_request_id' => $beautyRequestId,
                        'current_status'    => $beautyReq?->status ?? 'not_found',
                    ], $payload);

                    DB::commit();

                    return [
                        'success'    => false,
                        'error'      => 'beauty_request_expired_or_cancelled',
                        'payment_id' => $paymentId,
                    ];
                }
            }
            // ─────────────────────────────────────────────────────────────
            // 4-B) Verify (بعد از پاس شدن گاردها)
            // ─────────────────────────────────────────────────────────────
            $verified = $this->gateway->verify($refNum);

            // بررسی مبلغ برای جلوگیری از Partial Payment
            if ($verified['verified_amount'] !== (int) $locked->amount) {
                throw new RuntimeException(
                    sprintf(
                        'مبلغ تأیید (%d) با سفارش (%d) مطابقت ندارد.',
                        $verified['verified_amount'],
                        $locked->amount
                    )
                );
            }

            // الف) به‌روزرسانی رکورد پرداخت
            DB::table('payments')->where('id', $paymentId)->update([
                'status'      => self::PAY_PAID,
                'ref_num'     => $verified['ref_id'],
                'trace_no'    => $verified['trace_no'],
                'rrn'         => $verified['rrn'],
                'terminal_id' => config('payment.saman.terminal_id'),
                'paid_at'     => now(),
                'verified_at' => now(),
                'last_error'  => null,
                'updated_at'  => now(),
            ]);

            // ب) انتقال وضعیت Order
            $this->orderService->transition(
                (int) $payment->order_id,
                OrderService::STATUS_PAID,
                (int) $payment->id
            );

            // ─────────────────────────────────────────────────────────────
            // ج) ثبت تراکنش‌های مالی و کیف پول (بصورت مستقیم و مطمئن)
            // ─────────────────────────────────────────────────────────────

            // ۱. واریز مبلغ پرداختی از درگاه به کیف پول کاربر (شارژ اولیه)
            $this->financialService->recordWalletTransaction(
                userId:      $order->user_id,
                type:        1, // 1 = واریز (Deposit)
                subjectId:   1, // 1 = Payment
                subjectRef:  $paymentId,
                amount:      $locked->amount,
                description: "واریز از درگاه سامان (شماره پیگیری: {$verified['ref_id']})"
            );
            if (isset($order->provider_id))
            {
                $this->financialService->recordWalletTransaction(
                    userId:      $order->provider_id,
                    type:        1, // 1 = واریز (Deposit)
                    subjectId:   2, // 2 = Order
                    subjectRef:  $order->id,
                    amount:      $locked->amount,
                    description: "واریز بابت سفارش #{$order->id}"
                );
            }

            // ۲. اگر هدف پرداخت "شارژ کیف پول" (reason_id = 2) نبود، مبلغ را بابت سفارش برداشت می‌کنیم
            // با این کار گردش مالی (درگاه -> کیف پول -> پرداخت سفارش) به طور کامل و شفاف ثبت می‌شود.
            if ((int) $order->reason_id !== 2) {
                $this->financialService->recordWalletTransaction(
                    userId:      $order->user_id,
                    type:        2, // 2 = برداشت (Withdrawal)
                    subjectId:   2, // 2 = Order
                    subjectRef:  $order->id,
                    amount:      $locked->amount,
                    description: "پرداخت هزینه سفارش #{$order->id}"
                );
            }

            // د) رزرو قطعی نوبت در جدول نوبت‌ها
            if ($order->reason_id === 1 && $slotId !== null) {
                DB::table('appointment_slots')
                    ->where('id', $slotId)
                    ->update([
                        'status'       => 'booked',
                        'patient_id'   => $order->user_id,
                        'order_id'     => $order->id,
                        'booking_time' => now(),
                        'updated_at'   => now(),
                    ]);

                // حذف قفل موقت از Redis
                Redis::del("slot:reservation:{$slotId}");

                Log::info('[PaymentService] Appointment booked successfully', [
                    'slot_id'    => $slotId,
                    'patient_id' => $order->user_id,
                    'order_id'   => $order->id,
                ]);
            }
            // 2. شارژ کیف پول کاربر

            // 2. اگر سفارش بابت "مشاوره متنی (چت)" بود (reason_id = 3)
            if ($chatRoomId !== null) {
                // *** بررسی، بروزرسانی یا افزودن بیمار (کاربر خریدار) به اتاق چت ***

                $participantExists = DB::table('room_participants')
                    ->where('room_id', $chatRoomId)
                    ->where('user_id', $order->user_id)
                    ->exists();

                if ($participantExists) {
                    // کاربر از قبل بوده، فقط وضعیتش فعال می‌شود
                    DB::table('room_participants')
                        ->where('room_id', $chatRoomId)
                        ->where('user_id', $order->user_id)
                        ->update([
                            'status'     => 1,
                            'updated_at' => now(),
                        ]);
                } else {
                    // کاربر اصلاً نبوده، به عنوان شرکت‌کننده فعال ساخته می‌شود
                    DB::table('room_participants')->insert([
                        'room_id'    => $chatRoomId,
                        'user_id'    => $order->user_id, // کاربر خریدار (بیمار)
                        'status'     => 1, // وضعیت فعال
                        'joined_at'  => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                Log::info('[PaymentService] User added/updated in Chat Room successfully', [
                    'room_id' => $chatRoomId,
                    'user_id' => $order->user_id,
                    'order_id' => $order->id,
                    'action'  => $participantExists ? 'updated' : 'inserted'
                ]);
            }
            if ((int) $order->reason_id === 7 && !empty($order->reason_ref)) {
                $historyId = (int) $order->reason_ref;

                $history = DB::table('doctor_plan_purchase_histories')
                    ->where('id', $historyId)
                    ->lockForUpdate()
                    ->first();

                // گارد ۱: history باید وجود داشته باشد
                // گارد ۲: history باید متعلق به همین پزشک باشد
                // گارد ۳: history باید payment_status = 0 باشد (یعنی معلق/پرداخت‌نشده)
                $isValid = $history
                    && (int) $history->doctor_id === (int) $order->user_id
                    && (int) $history->payment_status === 0
                    && (string) $history->transaction_id === (string) $order->id;

                if ($isValid) {
                    $subscriptionId = (int) $history->subscription_id;
                    $expiresAt = now()->addDays((int) $history->duration_days);

                    DB::table('doctor_subscriptions')
                        ->where('id', $subscriptionId)
                        ->update([
                            'plan_id'       => $history->plan_id,
                            'paid_price'    => $history->paid_price,
                            'duration_days' => $history->duration_days,
                            'status'        => 1,
                            'starts_at'     => now(),
                            'expires_at'    => $expiresAt,
                            'updated_at'    => now(),
                        ]);

                    DB::table('doctor_plan_purchase_histories')
                        ->where('id', $history->id)
                        ->update([
                            'payment_status'  => 1,
                            'payment_gateway' => 'saman',
                            'authority'       => $verified['ref_id'],
                            'starts_at'       => now(),
                            'expires_at'      => $expiresAt,
                            'updated_at'      => now(),
                        ]);

                    // ═════════════════════════════════════════════════════════
                    // 🟢 بخش جدید: شارژ کیف پول مجازی جستجو + ۲۰٪ هدیه سیستم
                    // ═════════════════════════════════════════════════════════
                    $doctorId   = (int) $order->user_id;
                    $baseAmount = (float) $locked->amount;
                    $giftBonus  = (float) ($baseAmount * 0.20); // ۲۰ درصد هدیه
                    $totalCharge = $baseAmount + $giftBonus;

                    // ایجاد کیف پول در صورت عدم وجود
                    DB::table('doctor_ad_wallets')->insertOrIgnore([
                        'doctor_id'  => $doctorId,
                        'balance'    => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    // قفل ردیف برای جلوگیری از تداخل موجودی
                    $adWallet = DB::table('doctor_ad_wallets')
                        ->where('doctor_id', $doctorId)
                        ->lockForUpdate()
                        ->first();

                    $newBalance = (float) $adWallet->balance + $totalCharge;

                    // آپدیت موجودی کیف پول مجازی
                    DB::table('doctor_ad_wallets')
                        ->where('doctor_id', $doctorId)
                        ->update([
                            'balance'    => $newBalance,
                            'updated_at' => now(),
                        ]);

                    // ثبت لاگ تراکنش مالی کیف پول مجازی
                    DB::table('doctor_ad_wallet_transactions')->insert([
                        [
                            'doctor_id'     => $doctorId,
                            'amount'        => $baseAmount,
                            'balance_after' => (float) $adWallet->balance + $baseAmount,
                            'type'          => 1, // ۱ = شارژ از خرید پلن
                            'subject_type'  => 'order',
                            'subject_id'    => $order->id,
                            'description'   => "شارژ کیف پول نمایش بابت خرید پلن #{$history->plan_id}",
                            'created_at'    => now(),
                            'updated_at'    => now(),
                        ],
                        [
                            'doctor_id'     => $doctorId,
                            'amount'        => $giftBonus,
                            'balance_after' => $newBalance,
                            'type'          => 2, // ۲ = شارژ هدیه/تشویقی سیستم
                            'subject_type'  => 'order',
                            'subject_id'    => $order->id,
                            'description'   => "بونس و شارژ هدیه سیستم (۲۰٪) بابت خرید پلن #{$history->plan_id}",
                            'created_at'    => now(),
                            'updated_at'    => now(),
                        ]
                    ]);

                    \Log::info('[PaymentService] VIP Plan activated & Ad Wallet credited', [
                        'doctor_id'       => $doctorId,
                        'subscription_id' => $subscriptionId,
                        'plan_id'         => $history->plan_id,
                        'order_id'        => $order->id,
                        'history_id'      => $historyId,
                        'base_amount'     => $baseAmount,
                        'gift_bonus'      => $giftBonus,
                        'total_credited'  => $totalCharge,
                    ]);
                } else {
                    \Log::warning('[PaymentService] VIP history invalid/superseded — skipping activation', [
                        'order_id'   => $order->id,
                        'history_id' => $historyId,
                        'status'     => $history->payment_status ?? 'not_found',
                    ]);
                }
            }

            if ((int) $order->reason_id === 4 && !empty($order->reason_ref)) {
                $medicalRequestId = (int) $order->reason_ref;

                DB::table('user_medical_center_requests')
                    ->where('id', $medicalRequestId)
                    ->whereIn('status', [0]) // وضعیتِ "در انتظار پرداخت"
                    ->update([
                        'status' => 1, // وضعیت 2 = پرداخت شده / ارجاع به مرکز جهت اعزام پرستار
                        'updated_at' => now(),
                    ]);

                Log::info('[PaymentService] Medical request paid successfully', [
                    'medical_request_id' => $medicalRequestId,
                    'order_id' => $order->id,
                ]);
            }
            if ((int) $order->reason_id === 5 && !empty($order->reason_ref)) {
                $labRequestId = (int) $order->reason_ref;

                DB::table('users_labs_requests')
                    ->where('id', $labRequestId)
                    ->whereIn('status', [0, 1])
                    ->update([
                        'status' => 2,
                        'updated_at' => now(),
                    ]);

                Log::info('[PaymentService] Lab request paid successfully', [
                    'lab_request_id' => $labRequestId,
                    'order_id' => $order->id,
                ]);
            }
            if ((int) $order->reason_id === 6 && !empty($order->reason_ref)) {
                $pharmacyReqId = (int) $order->reason_ref;

                DB::table('users_pharmacy_requests')
                    ->where('id', $pharmacyReqId)
                    ->update([
                        'status' => 2, // وضعیت 2 = پرداخت شده / در حال آماده‌سازی
                        'updated_at' => now(),
                    ]);
            }
            if ($order->reason_id === 8) {
                DB::table('doctor_info')->where('user_id', $order->user_id)->update([
                    'has_paid_subscription' => 1,
                    'updated_at' => now(),
                    'paid_subscription_at'=>now()
                ]);

                Log::info('[PaymentService] Doctor subscription fee paid successfully', [
                    'doctor_id' => $order->user_id,
                    'order_id'  => $order->id,
                ]);
            }
            if ((int) $order->reason_id === 9 && !empty($order->reason_ref)) {
                $historyId = (int) $order->reason_ref;

                // پیدا کردن تاریخچه معلق
                $history = DB::table('plan_history')
                    ->where('id', $historyId)
                    ->where('payment_status', 0)
                    ->first();

                if ($history) {
                    // تغییر وضعیت فاکتور/تاریخچه به پرداخت شده (1)
                    DB::table('plan_history')
                        ->where('id', $historyId)
                        ->update([
                            'payment_status' => 1,
                            'updated_at' => now(),
                        ]);

                    // واکشی مشخصات پلن برای محاسبه تاریخ انقضا
                    $planData = DB::table('subscription_plans')->where('id', $history->plan_id)->first();
                    $duration = $planData ? $planData->duration_days : 30;
                    $endDate = now()->addDays($duration);

                    // بروزرسانی یا درج در جدول user_plans
                    DB::table('user_plans')->updateOrInsert(
                        ['user_id' => $order->user_id],
                        [
                            'plan_id'    => $history->plan_id,
                            'start_date' => now(),
                            'end_date'   => $endDate,
                            'is_active'  => 1,
                            'updated_at' => now(),
                        ]
                    );

                    Log::info('[PaymentService] User subscription plan activated successfully', [
                        'user_id'    => $order->user_id,
                        'plan_id'    => $history->plan_id,
                        'history_id' => $historyId,
                        'order_id'   => $order->id,
                    ]);
                }
            }
            if ((int) $order->reason_id === 10 && !empty($order->reason_ref)) {
                $beautyRequestId = (int) $order->reason_ref;

                DB::table('users_beauty_requests')
                    ->where('id', $beautyRequestId)
                    ->whereIn('status', [0, 1])
                    ->update([
                        'status'     => 2,
                        'updated_at' => now(),
                    ]);

                Log::info('[PaymentService] Beauty request paid successfully', [
                    'beauty_request_id' => $beautyRequestId,
                    'order_id'          => $order->id,
                ]);
            }
            if ($order->reason_id === 11) {
                DB::table('beauty_clinic_info')
                    ->where('user_id', $order->reason_ref)
                    ->update([
                        'has_paid_subscription' => 1,
                        'subscription_paid_at'  => now(),
                        'updated_at'            => now(),
                    ]);


                Log::info('[PaymentService] Beauty Clinic subscription fee paid successfully', [
                    'beauty_id' => $order->user_id,
                    'order_id'  => $order->id,
                ]);
            }
            if ($order->reason_id === 12) {
                DB::table('labs_info')
                    ->where('user_id', $order->reason_ref)
                    ->update([
                        'has_paid_subscription' => 1,
                        'subscription_paid_at'  => now(),
                        'updated_at'            => now(),
                    ]);


                Log::info('[PaymentService] Beauty Clinic subscription fee paid successfully', [
                    'beauty_id' => $order->user_id,
                    'order_id'  => $order->id,
                ]);
            }
            if ($order->reason_id === 13) {
                DB::table('pharmacies_info')
                    ->where('user_id', $order->reason_ref)
                    ->update([
                        'has_paid_subscription' => 1,
                        'subscription_paid_at'  => now(),
                        'updated_at'            => now(),
                    ]);


                Log::info('[PaymentService] Beauty Clinic subscription fee paid successfully', [
                    'beauty_id' => $order->user_id,
                    'order_id'  => $order->id,
                ]);
            }
            if ($order->reason_id === 14) {
                DB::table('medical_centers_info')
                    ->where('user_id', $order->reason_ref)
                    ->update([
                        'has_paid_subscription' => 1,
                        'subscription_paid_at'  => now(),
                        'updated_at'            => now(),
                    ]);


                Log::info('[PaymentService] Beauty Clinic subscription fee paid successfully', [
                    'beauty_id' => $order->user_id,
                    'order_id'  => $order->id,
                ]);
            }
            $this->logGateway($paymentId, 'verify_success', [
                'ref_num' => $refNum,
                'amount'  => $locked->amount,
            ], $verified['raw']);

            Log::info('[PaymentService] Verified', [
                'payment_id' => $paymentId,
                'order_id'   => $payment->order_id,
                'ref_num'    => $verified['ref_id'],
                'amount'     => $locked->amount,
            ]);

            DB::commit(); // همه عملیات با موفقیت انجام شد

            return [
                'success'    => true,
                'ref_num'    => $verified['ref_id'],
                'payment_id' => $paymentId,
            ];

        } catch (\Throwable $e) {
            DB::rollBack(); // برگرداندن تمام تغییرات دیتابیسیِ داخل تراکنش

            // حالا که رول‌بک شده است، عملیات خطایابی و لاگ را روی رکوردهای آزاد انجام می‌دهیم
            $this->markFailed($paymentId, $e->getMessage());

            if ($refNum !== '') {
                Log::critical('[PaymentService] VERIFY FAILED AFTER DEBIT — MANUAL REVIEW NEEDED', [
                    'payment_id' => $paymentId,
                    'ref_num'    => $refNum,
                    'amount'     => $locked->amount ?? null,
                    'error'      => $e->getMessage(),
                ]);
            }


            if ( $slotId !== null) {
                DB::table('appointment_slots')
                    ->where('id', $slotId)
                    ->where('status', '!=', 'booked')
                    ->update([
                        'patient_id' => null,
                        'updated_at' => now(),
                    ]);
                Redis::del("slot:reservation:{$slotId}");
            }

            $this->logGateway($paymentId, 'verify_failed', $payload, ['error' => $e->getMessage()]);

            return ['success' => false, 'error' => 'verify_failed', 'payment_id' => $paymentId];
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // استرداد
    // ═══════════════════════════════════════════════════════════════

    /**
     * @throws RuntimeException
     */
    public function refund(int $paymentId, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($paymentId, $reason): bool {
            $payment = DB::table('payments')
                ->where('id', $paymentId)
                ->where('status', self::PAY_PAID)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new RuntimeException("پرداخت #{$paymentId} قابل استرداد نیست.");
            }

            if (empty($payment->rrn)) {
                throw new RuntimeException("RRN برای پرداخت #{$paymentId} موجود نیست.");
            }

            $this->gateway->reverse(
                refNum: (string) $payment->ref_num,
                rrn:    (string) $payment->rrn,
                amount: (int)    $payment->amount,
            );

            DB::table('payments')->where('id', $paymentId)->update([
                'status'     => self::PAY_REFUNDED,
                'updated_at' => now(),
            ]);

            $this->orderService->transition(
                (int) $payment->order_id,
                OrderService::STATUS_REFUNDED
            );

            $this->financialService->refundPayment(
                orderId: (int) $payment->order_id,
                reason:  $reason,
            );

            $this->logGateway($paymentId, 'reverse', [
                'ref_num' => $payment->ref_num,
                'rrn'     => $payment->rrn,
                'reason'  => $reason,
            ], ['result' => 'reversed']);

            return true;
        });
    }

    // ─── متدهای کمکی ───────────────────────────────────────────────

    private function generateResNum(int $orderId): string
    {
        return strtoupper(
            substr(hash('sha256', $orderId . microtime(true) . random_bytes(4)), 0, 16)
        );
    }


    private function markFailed(int $paymentId, string $reason): void
    {
        DB::table('payments')->where('id', $paymentId)->update([
            'status'     => self::PAY_FAILED,
            'last_error' => mb_substr($reason, 0, 255),
            'updated_at' => now(),
        ]);
    }

    private function logCallback(
        int    $paymentId,
        string $authority,
        string $refId,
        array  $payload
    ): void {
        try {
            DB::table('payment_callbacks')->insertOrIgnore([
                'payment_id'  => $paymentId,
                'authority'   => $authority,
                'ref_id'      => $refId ?: null,
                'raw_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'ip_address'  => request()->ip(),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[PaymentService] Callback log failed', ['error' => $e->getMessage()]);
        }
    }

    private function logGateway(
        int    $paymentId,
        string $step,
        array  $request,
        array  $response
    ): void {
        try {
            DB::table('payment_gateway_logs')->insert([
                'payment_id'    => $paymentId,
                'gateway'       => 'saman',
                'step'          => $step,
                'request_data'  => json_encode($request,  JSON_UNESCAPED_UNICODE),
                'response_data' => json_encode($response, JSON_UNESCAPED_UNICODE),
                'ip_address'    => request()->ip(),
                'created_at'    => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[PaymentService] Gateway log failed', ['error' => $e->getMessage()]);
        }
    }
    private function assignLabQueueNumberOrFail(int $labRequestId): ?int
    {
        // ریکوئست را قفل می‌کنیم
        $req = DB::table('users_labs_requests')
            ->where('id', $labRequestId)
            ->lockForUpdate()
            ->first();

        if (! $req) {
            throw new RuntimeException('درخواست آزمایشگاه یافت نشد.');
        }

        // 🟢 تغییر جدید: اگر درخواست در منزل (visit_type = 1) است، محدودیت رزرو و شماره صف اعمال نمی‌شود
        if (isset($req->visit_type) && (int)$req->visit_type === 1) {
            return null; // بدون خطای ظرفیت، متد با موفقیت خارج می‌شود
        }
        // اگر قبلا شماره صف گرفته، idempotent
        if (!empty($req->daily_queue_number)) {
            return (int) $req->daily_queue_number;
        }

        // قوانین از ردیس
        $redisKey = "lab_rules_config:{$req->lab_id}";
        $rulesJson = Redis::get($redisKey);
        if (!$rulesJson) {
            throw new RuntimeException('تنظیمات شیفت‌ها برای این آزمایشگاه یافت نشد.');
        }
        $rules = json_decode($rulesJson, true);

        // ۱) چک روز فعال
        $dayOfWeek = \Carbon\Carbon::parse($req->appointment_date)->dayOfWeek;
        $activeDays = $rules['active_days'] ?? [];
        if (!in_array($dayOfWeek, $activeDays)) {
            throw new RuntimeException('آزمایشگاه در تاریخ انتخابی فعالیتی ندارد.');
        }

        // ۲) چک شیفت فعال
        $shiftType = (int)$req->shift_type;
        $shiftConfig = $rules['shifts'][$shiftType] ?? null;
        if (!$shiftConfig || empty($shiftConfig['isActive'])) {
            throw new RuntimeException('شیفت انتخابی غیرفعال است.');
        }

        // ۳) چک محدودیت زمانی امروز (۱ ساعت مانده)
        $appointmentDateOnly = \Carbon\Carbon::parse($req->appointment_date)->toDateString();

        // ترکیب تاریخ دقیق نوبت با ساعت پایان شیفت
        $shiftEnd = \Carbon\Carbon::parse($appointmentDateOnly . ' ' . $shiftConfig['end']);
        Log::info('DATE LOGGG!!!', ['DATE' => $shiftEnd,'APPOINT'=>$appointmentDateOnly,'NOW'=>now()->toDateString()]);

        // بررسی اینکه آیا از زمان مجاز (یک ساعت مانده به پایان این شیفت در آن تاریخ مشخص) گذشته‌ایم؟
        if (now()->greaterThanOrEqualTo($shiftEnd->copy()->subHour())) {
            throw new RuntimeException('زمان مجاز برای پرداخت و قطعی کردن این شیفت به پایان رسیده است.');
        }

        // ۴) محاسبه max صف برای همان lab/date/shift با قفل
        $maxQueueNumber = DB::table('users_labs_requests')
            ->where('lab_id', $req->lab_id)
            ->where('appointment_date', $req->appointment_date)
            ->where('shift_type', $req->shift_type)
            ->lockForUpdate()
            ->max('daily_queue_number');

        $dailyQueueNumber = ((int)($maxQueueNumber ?? 0)) + 1;

        // ۵) ظرفیت
        $shiftCapacity = (int)($shiftConfig['capacity'] ?? 0);
        if ($dailyQueueNumber > $shiftCapacity) {
            throw new RuntimeException('ظرفیت این شیفت تکمیل شده است.');
        }

        // ۶) ثبت شماره صف روی خود درخواست
        DB::table('users_labs_requests')
            ->where('id', $labRequestId)
            ->update([
                'daily_queue_number' => $dailyQueueNumber,
                'updated_at' => now(),
            ]);

        return $dailyQueueNumber;
    }

}
