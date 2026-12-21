<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;

class ReviewController extends Controller
{
    public function getReviewInfo(Request $request, string $orderType, $orderId)
    {
        try {
            $allowedTypes = ['doctor', 'lab', 'pharmacy', 'nurse', 'beauty_clinic'];

            if (!in_array($orderType, $allowedTypes, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'نوع سرویس نامعتبر است.',
                ], 422);
            }

            if (!is_numeric($orderId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'شناسه سفارش نامعتبر است.',
                ], 422);
            }

            $userId = $request->user()->id;
            $orderId = (int) $orderId;
            $orderData = null;

            switch ($orderType) {
                case 'doctor':
                    $orderData = $this->resolveDoctorOrder($orderId, $userId);
                    break;

                case 'lab':
                case 'pharmacy':
                case 'nurse':
                case 'beauty_clinic':
                    // TODO: پس از ارسال ساختار جداول هر سرویس، متد resolve مربوطه اینجا اضافه می‌شود
                    return response()->json([
                        'success' => false,
                        'message' => 'ثبت نظر برای این سرویس به‌زودی فعال می‌شود.',
                    ], 501);
            }

            if (!$orderData) {
                return response()->json([
                    'success' => false,
                    'message' => 'سفارش مورد نظر یافت نشد یا متعلق به شما نیست.',
                ], 404);
            }

            // بررسی وجود نظر قبلی در جدول reviews (یکسان برای همه سرویس‌ها)
            $existingReview = DB::table('reviews')
                ->where('order_type', $orderType)
                ->where('order_id', $orderId)
                ->select('id', 'rating', 'comment', 'created_at')
                ->first();

            return response()->json([
                'success' => true,
                'data'    => [
                    'order'           => $orderData,
                    'has_reviewed'    => $existingReview !== null,
                    'can_review'      => $orderData['is_completed'] && $existingReview === null,
                    'existing_review' => $existingReview ? [
                        'id'         => (int) $existingReview->id,
                        'rating'     => (int) $existingReview->rating,
                        'comment'    => $existingReview->comment,
                        'created_at' => $existingReview->created_at,
                    ] : null,
                ],
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطا در دریافت اطلاعات سفارش',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * استخراج اطلاعات استاندارد نوبت پزشک
     */
    private function resolveDoctorOrder(int $orderId, int $userId): ?array
    {
        $slot = DB::table('appointment_slots')
            ->join('users as doctor_user', 'appointment_slots.doctor_id', '=', 'doctor_user.id')
            ->join('doctor_info', 'doctor_user.id', '=', 'doctor_info.user_id')
            ->leftJoin('specialties', 'doctor_info.specialty_id', '=', 'specialties.id')
            ->where('appointment_slots.id', $orderId)
            ->where('appointment_slots.patient_id', $userId)
            ->select(
                'appointment_slots.id',
                'appointment_slots.slot_date',
                'appointment_slots.start_time',
                'appointment_slots.status',
                'appointment_slots.doctor_id',
                'doctor_user.name as doctor_name',
                'doctor_user.gender as doctor_gender',
                'doctor_info.image_url as doctor_image',
                'specialties.name as specialty_name'
            )
            ->first();

        if (!$slot) {
            return null;
        }

        $isCompleted = (
            $slot->status === 'completed' ||
            $slot->status == 3 ||
            $slot->status === 'done'
        );

        if ($slot->doctor_image) {
            $providerImage = asset('storage/' . $slot->doctor_image);
        } else {
            $providerImage = $slot->doctor_gender == 1
                ? 'https://app.mediraai.com/gqLysliLIWKVmOqsZXUmDDw70YsfpHBPCAlj1IKs.png'
                : 'https://app.mediraai.com/doc-Photoroom.png';
        }

        return [
            'id'                => (int) $slot->id,
            'type'              => 'doctor',
            'provider_id'       => (int) $slot->doctor_id,
            'provider_name'     => $slot->doctor_name,
            'provider_subtitle' => $slot->specialty_name,
            'provider_image'    => $providerImage,
            'date'              => $slot->slot_date,
            'time'              => $slot->start_time,
            'status'            => $slot->status,
            'is_completed'      => $isCompleted,
        ];
    }


    public function getProviderReviews(Request $request)
    {
        $providerId =auth()->user()->id;

        $reviews = DB::table('reviews')
            ->where('provider_id', $providerId)
            ->leftJoin('users', 'reviews.user_id', '=', 'users.id')
            ->select(
                'reviews.id',
                'reviews.rating',
                'reviews.comment',
                'reviews.created_at as date',
                DB::raw("users.name AS patientName")
            )
            ->orderByDesc('reviews.id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $reviews
        ], 200);
    }

    public function storeReview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'order_type' => 'required|in:doctor,lab,pharmacy,nurse',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'اطلاعات ارسالی نامعتبر است.',
                'errors' => $validator->errors()
            ], 422);
        }

        $userId = $request->user()->id;
        $orderId = $request->input('order_id');
        $orderType = $request->input('order_type');

        $isCompleted = false;
        $orderExists = false;
        $providerId = null;

        switch ($orderType) {
            case 'lab':
                $order = DB::table('users_labs_requests')
                    ->where('id', $orderId)
                    ->where('user_id', $userId)
                    ->first();
                if ($order) {
                    $orderExists = true;
                    $providerId = $order->lab_id; // ستون شناسه آزمایشگاه در جدول
                    if (in_array($order->status, [4, 5])) {
                        $isCompleted = true;
                    }
                }
                break;

            case 'pharmacy':
                $order = DB::table('users_pharmacy_requests')
                    ->where('id', $orderId)
                    ->where('user_id', $userId)
                    ->first();
                if ($order) {
                    $orderExists = true;
                    $providerId = $order->pharmacy_id; // ستون شناسه داروخانه
                    if (in_array($order->status, [5, 6])) {
                        $isCompleted = true;
                    }
                }
                break;

            case 'nurse':
                $order = DB::table('user_medical_center_requests')
                    ->where('id', $orderId)
                    ->where('user_id', $userId)
                    ->first();
                if ($order) {
                    $orderExists = true;
                    $providerId = $order->medical_center_id; // ستون شناسه پرستار
                    if ($order->status == 4) {
                        $isCompleted = true;
                    }
                }
                break;

            case 'doctor':
                $order = DB::table('appointment_slots')
                    ->where('id', $orderId)
                    ->where('patient_id', $userId)
                    ->first();
                if ($order) {
                    $orderExists = true;
                    $providerId = $order->doctor_id; // ستون شناسه پزشک
                    if ($order->status === 'completed' || $order->status == 3 || $order->status == 'done') {
                        $isCompleted = true;
                    }
                }
                break;
        }

        if (!$orderExists) {
            return response()->json([
                'success' => false,
                'message' => 'سفارش مورد نظر یافت نشد یا متعلق به شما نیست.'
            ], 404);
        }

        if (!$isCompleted) {
            return response()->json([
                'success' => false,
                'message' => 'ثبت نظر تنها برای درخواست‌های تکمیل‌شده امکان‌پذیر است.'
            ], 403);
        }

        if (!$providerId) {
            return response()->json([
                'success' => false,
                'message' => 'شناسه سرویس‌دهنده برای این سفارش یافت نشد.'
            ], 400);
        }

        $existingReview = DB::table('reviews')
            ->where('order_type', $orderType)
            ->where('order_id', $orderId)
            ->first();

        if ($existingReview) {
            return response()->json([
                'success' => false,
                'message' => 'شما قبلاً برای این درخواست نظر خود را ثبت کرده‌اید.'
            ], 400);
        }

        // ثبت نظر با شناسه سرویس‌دهنده
        DB::table('reviews')->insert([
            'user_id' => $userId,
            'provider_id' => $providerId,
            'order_id' => $orderId,
            'order_type' => $orderType,
            'rating' => $request->input('rating'),
            'comment' => $request->input('comment'),
            'created_at' => Carbon::now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'نظر شما با موفقیت ثبت شد.'
        ], 201);
    }
}
