<?php

namespace App\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class BaleErrorLogger
{
    /**
     * خطاهایی که نباید به کانال بله ارسال شوند (خطاهای معمولی کاربر)
     */
    protected static array $ignoredExceptions = [
        ValidationException::class,
        AuthenticationException::class,
        AuthorizationException::class,
        AccessDeniedHttpException::class,
        ThrottleRequestsException::class,
        NotFoundHttpException::class,
    ];

    public static function report(Throwable $e): void
    {
        if (! config('services.bale.enabled')) {
            Log::warning('BaleErrorLogger: ارسال غیرفعال است (services.bale.enabled = false)');
            return;
        }

        foreach (self::$ignoredExceptions as $ignored) {
            if ($e instanceof $ignored) {
                return;
            }
        }

        $token = config('services.bale.token');
        $chatId = config('services.bale.channel_id');

        if (! $token || ! $chatId) {
            Log::warning('BaleErrorLogger: توکن یا شناسه کانال تنظیم نشده است', [
                'has_token' => ! empty($token),
                'chat_id' => $chatId,
            ]);
            return;
        }

        try {
            $message = self::formatMessage($e);

            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->post("https://tapi.bale.ai/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $message,
                ]);

            if ($response->failed()) {
                Log::error('BaleErrorLogger: خطا در پاسخ API بله', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }
        } catch (Throwable $baleException) {
            Log::error('BaleErrorLogger: خطا در اتصال به بله', [
                'message' => $baleException->getMessage(),
            ]);
        }
    }

    protected static function formatMessage(Throwable $e): string
    {
        $request = app()->runningInConsole() ? null : request();

        $env = app()->environment();
        $appName = config('app.name');
        $time = now()->format('Y-m-d H:i:s');
        $exceptionClass = get_class($e);
        $errorMessage = $e->getMessage() ?: 'بدون پیام';
        $location = $e->getFile() . ':' . $e->getLine();

        $lines = [
            "🚨 خطای مرکزی | {$appName} ({$env})",
            "🕒 زمان: {$time}",
            "📌 نوع: {$exceptionClass}",
            "💬 پیام: {$errorMessage}",
            "📍 مسیر: {$location}",
        ];

        if ($request) {
            $userId = optional($request->user())->id ?? 'مهمان';
            $lines[] = "🌐 درخواست: {$request->method()} {$request->fullUrl()}";
            $lines[] = "👤 کاربر: {$userId}";
            $lines[] = '🌐 ar-real-ip: ' . ($request->header('ar-real-ip') ?? '-');
            $lines[] = '🌐 CF-Connecting-IP: ' . ($request->header('CF-Connecting-IP') ?? '-');
            $lines[] = '🌐 X-Real-IP: ' . ($request->header('X-Real-IP') ?? '-');
            $lines[] = '🌐 Request IP: ' . ($request->ip() ?? '-');
        } else {
            $lines[] = '💻 اجرا از طریق Console / Queue';
        }

        $trace = collect(explode("\n", $e->getTraceAsString()))
            ->take(5)
            ->implode("\n");

        $lines[] = "\n🔍 Trace:\n{$trace}";

        // محدودیت طول پیام در API بله (4096 کاراکتر)
        return Str::limit(implode("\n", $lines), 3900);
    }
    /**
     * ارسال یک پیام لاگ (غیرخطا) به کانال بله
     *
     * @param string $message متن پیام
     * @param string $level یکی از: info, warning, notice, debug, critical
     * @param array<string, mixed> $context دادههای اضافی که به انتهای پیام اضافه میشود
     */
    public static function log(string $message, string $level = 'info', array $context = []): bool
    {
        if (! config('services.bale.enabled')) {
            Log::warning('BaleErrorLogger: ارسال غیرفعال است (services.bale.enabled = false)');
            return false;
        }

        $icon = match ($level) {
            'critical' => '🔥',
            'warning'  => '⚠️',
            'debug'    => '🐞',
            default    => 'ℹ️',
        };

        $lines = [
            "{$icon} لاگ | " . config('app.name') . ' (' . app()->environment() . ')',
            '🕒 زمان: ' . now()->format('Y-m-d H:i:s'),
            '📊 سطح: ' . $level,
            '💬 پیام: ' . $message,
        ];

        foreach ($context as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $lines[] = "• {$key}: {$value}";
        }

        return self::send(Str::limit(implode("\n", $lines), 3900));
    }

    /**
     * هستهٔ ارسال متن خام به بله. برای report و log مشترک است.
     */
    protected static function send(string $text): bool
    {
        $token  = config('services.bale.token');
        $chatId = config('services.bale.channel_id');

        if (! $token || ! $chatId) {
            Log::warning('BaleErrorLogger: توکن یا شناسه کانال تنظیم نشده است', [
                'has_token' => ! empty($token),
                'chat_id'   => $chatId,
            ]);
            return false;
        }

        try {
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->post("https://tapi.bale.ai/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text'    => $text,
                ]);

            if ($response->failed()) {
                Log::error('BaleErrorLogger: خطا در پاسخ API بله', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return false;
            }

            return true;
        } catch (Throwable $baleException) {
            Log::error('BaleErrorLogger: خطا در اتصال به بله', [
                'message' => $baleException->getMessage(),
            ]);
            return false;
        }
    }

}
