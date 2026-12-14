<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class IsActiveService
{
    protected array $roles = ['lab'=>0,'pharmacy'=>0,'medical-center'=>0,'beauty-clinic'=>0];
    /**
     * مسیری که کاربر احراز نشده باید به آن ریدایرکت شود.
     */
    public function handle(Request $request, Closure $next, string $serviceKey)
    {


        // بررسی وجود سرویس و فعال بودن آن (status == 1)
        if (isset($this->roles[$serviceKey]) && $this->roles[$serviceKey] === 0) {
            return response()->json([
                'success' => false,
                'message' => 'این سرویس در حال حاضر غیرفعال است یا وجود ندارد.'
            ], 403);
        }

        return $next($request);
    }
}
