<?php

namespace App\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Http;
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
            return;
        }

        try {
            $message = self::formatMessage($e);

            Http::timeout(3)
                ->connectTimeout(2)
                ->post("https://tapi.bale.ai/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $message,
                ]);
        } catch (Throwable) {
            // از بروز خطای زنجیره‌ای در صورت قطعی یا کندی بله جلوگیری می‌شود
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
            $lines[] = "👤 کاربر: {$userId} | IP: {$request->ip()}";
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
}
