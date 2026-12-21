<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AppConfigController extends Controller
{
    public function index(Request $request)
    {
        $subscriptionsEnabled = false;

        $user = $request->user();
        $phone = $user?->phone ??  '';

        $phone = preg_replace('/^(\+98|0098|98)/', '0', trim((string) $phone));

        if ($phone === '09389082969' || str_starts_with($phone, '0996619')) {
            $subscriptionsEnabled = false;
        }

        return response()->json([
            'success' => true,
            'user' => $user,
            'data' => [
                'subscriptions_enabled' => $subscriptionsEnabled,
            ],
        ]);
    }
}

