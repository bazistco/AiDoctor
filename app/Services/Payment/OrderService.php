<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class OrderService
{
    // ─── وضعیت‌های order ───────────────────────────────────────────
    public const STATUS_PENDING   = 1;
    public const STATUS_PAID      = 2;
    public const STATUS_FAILED    = 3;
    public const STATUS_CANCELLED = 4;
    public const STATUS_REFUNDED  = 5;

    /** تراکنش‌های مجاز State Machine */
    private const TRANSITIONS = [
        self::STATUS_PENDING   => [self::STATUS_PAID, self::STATUS_FAILED, self::STATUS_CANCELLED],
        self::STATUS_PAID      => [self::STATUS_REFUNDED],
        self::STATUS_FAILED    => [],
        self::STATUS_CANCELLED => [],
        self::STATUS_REFUNDED  => [],
    ];

    /**
     * ایجاد سفارش جدید — Idempotent
     * اگر سفارش pending برای همین ترکیب وجود داشته باشد، همان برگردانده می‌شود.
     *
     * @return array{order_id: int, amount: int, is_new: bool}
     */
    public function createOrReuse(
        int     $userId,
        int     $reasonId,
        int     $reasonRef,
        int     $amount,
        ?string $description = null,
        int $providerId = null
    ): array {
        // بررسی سفارش فعال قبلی
        $existing = DB::table('orders')
            ->where('user_id',   $userId)
            ->where('reason_id', $reasonId)
            ->where('reason_ref', $reasonRef)
            ->where('status',    self::STATUS_PENDING)
            ->orderByDesc('created_at')
            ->first();

        if ($existing) {
            return [
                'order_id' => (int) $existing->id,
                'amount'   => (int) $existing->amount,
                'is_new'   => false,
            ];
        }

        $orderId = DB::table('orders')->insertGetId([
            'user_id'     => $userId,
            'reason_id'   => $reasonId,
            'reason_ref'  => $reasonRef,
            'amount'      => $amount,
            'status'      => self::STATUS_PENDING,
            'description' => $description,
            'created_at'  => now(),
            'updated_at'  => now(),
            'provider_id' => $providerId,
        ]);

        return [
            'order_id' => $orderId,
            'amount'   => $amount,
            'is_new'   => true,
        ];
    }
    /**
     * ایجاد سفارش اختصاصی برای خرید پلن با پشتیبانی از کد تخفیف
     * ستون amount همواره مبلغ نهایی قابل پرداخت (پس از کسر تخفیف) است.
     *
     * @return array{order_id: int, amount: int, gross_amount: int, discount_amount: int}
     */
    public function createPlanOrder(
        int     $userId,
        int     $reasonId,
        int     $reasonRef,
        int     $grossAmount,
        int     $finalAmount,
        ?string $discountCode = null,
        int     $discountAmount = 0,
        ?string $discountRef = null,
        ?array  $discountMeta = null,
        ?string $description = null
    ): array {
        $hasDiscount = ! empty($discountCode) && $discountAmount > 0;

        $orderId = DB::table('orders')->insertGetId([
            'user_id'         => $userId,
            'reason_id'       => $reasonId,
            'reason_ref'      => $reasonRef,
            'amount'          => $finalAmount,       // مبلغ نهایی برای درگاه و کال‌بک بانک
            'gross_amount'    => $grossAmount,       // مبلغ اصلی قبل از تخفیف
            'discount_code'   => $hasDiscount ? $discountCode : null,
            'discount_amount' => $hasDiscount ? $discountAmount : 0,
            // اگر نوع ستون discount_status در دیتابیس عددی (tinyint) است به جای 'applied' عدد 1 بگذارید
            'discount_status' => $hasDiscount ? 1 : null,
            'discount_ref'    => $hasDiscount ? $discountRef : null,
            'discount_meta'   => $hasDiscount && $discountMeta ? json_encode($discountMeta, JSON_UNESCAPED_UNICODE) : null,
            'status'          => self::STATUS_PENDING,
            'description'     => $description,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return [
            'order_id'        => $orderId,
            'amount'          => $finalAmount,
            'gross_amount'    => $grossAmount,
            'discount_amount' => $hasDiscount ? $discountAmount : 0,
        ];
    }

    /**
     * انتقال وضعیت با اعمال State Machine
     * از lockForUpdate استفاده می‌کند — باید داخل DB::transaction فراخوانی شود
     *
     * @throws RuntimeException
     */
    public function transition(int $orderId, int $toStatus, ?int $paymentId = null, array $extraAttributes = []): void
    {
        $order = DB::table('orders')
            ->where('id', $orderId)
            ->lockForUpdate()
            ->first();

        if (! $order) {
            throw new RuntimeException("سفارش #{$orderId} یافت نشد.");
        }

        $fromStatus = (int) $order->status;

        if (! in_array($toStatus, self::TRANSITIONS[$fromStatus] ?? [], true)) {
            throw new RuntimeException(
                "انتقال وضعیت از {$fromStatus} به {$toStatus} برای سفارش #{$orderId} مجاز نیست."
            );
        }

        // فیلدهای پیش‌فرض بر اساس وضعیت جدید
        $statusFields = match ($toStatus) {
            self::STATUS_PAID => array_filter([
                'paid_at'    => now(),
                'payment_id' => $paymentId,
            ], fn ($value) => ! is_null($value)),
            default => [],
        };

        // ترکیب داده‌ها و ذخیره
        $updateData = array_merge(
            [
                'status'     => $toStatus,
                'updated_at' => now(),
            ],
            $statusFields,
            $extraAttributes
        );

        DB::table('orders')->where('id', $orderId)->update($updateData);
    }

    /**
     * دریافت سفارش با قفل — باید داخل تراکنش استفاده شود
     *
     * @throws RuntimeException
     */
    public function findLocked(int $orderId): object
    {
        $order = DB::table('orders')
            ->where('id', $orderId)
            ->lockForUpdate()
            ->first();

        if (! $order) {
            throw new RuntimeException("سفارش #{$orderId} یافت نشد.");
        }

        return $order;
    }
}
