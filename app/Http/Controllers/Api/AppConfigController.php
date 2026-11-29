<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;

class AppConfigController extends Controller
{
    public function index()
    {
        // مقدار استاتیک فعلی: false یعنی اشتراک غیرفعال است، true یعنی فعال است
        $subscriptionsEnabled = false;

        return response()->json([
            'success' => true,
            'data' => [
                'subscriptions_enabled' => $subscriptionsEnabled,
            ],
        ]);
    }
}
