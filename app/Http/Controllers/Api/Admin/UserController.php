<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\FinnotechService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Kavenegar\KavenegarApi;

class UserController extends Controller
{
    /**
     * نگاشت نقش‌های ارائه‌دهنده خدمات به جدول و ستون‌های متناظر
     */
    private const PROVIDER_CONFIG = [
        'doctor' => [
            'table'         => 'doctor_info',
            'image_col'     => 'image_url',
            'national_col'  => 'national_code',
            'phone_col'     => null, // از users.phone استفاده می‌شود
            'documents'     => [
                'national_card'        => 'national_card_image',
                'medical_council_card' => 'medical_council_card_image',
                'clinic_license'       => 'clinic_license_image',
            ],
        ],
        'lab' => [
            'table'         => 'labs_info',
            'image_col'     => 'image',
            'national_col'  => 'manager_national_code',
            'phone_col'     => 'manager_phone',
            'documents'     => [
                'national_card'         => 'national_card_image',
                'business_license'      => 'business_license_image',
                'establishment_license' => 'establishment_license_image',
            ],
        ],
        'pharmacy' => [
            'table'         => 'pharmacies_info',
            'image_col'     => 'image',
            'national_col'  => 'manager_national_code',
            'phone_col'     => 'manager_phone',
            'documents'     => [
                'national_card'         => 'national_card_image',
                'business_license'      => 'business_license_image',
                'establishment_license' => 'establishment_license_image',
            ],
        ],
        'medical_center' => [
            'table'         => 'medical_centers_info',
            'image_col'     => 'image',
            'national_col'  => 'manager_national_code',
            'phone_col'     => 'manager_phone',
            'documents'     => [
                'national_card'         => 'national_card_image',
                'business_license'      => 'business_license_image',
                'establishment_license' => 'establishment_license_image',
            ],
        ],
        'beauty_clinic' => [
            'table'         => 'beauty_clinic_info',
            'image_col'     => 'image',
            'national_col'  => 'manager_national_code',
            'phone_col'     => 'manager_phone',
            'documents'     => [
                'national_card'         => 'national_card_image',
                'business_license'      => 'business_license_image',
                'establishment_license' => 'establishment_license_image',
            ],
        ],
    ];

    private function getProviderConfig(?string $role): ?array
    {
        return $role ? (self::PROVIDER_CONFIG[$role] ?? null) : null;
    }

    private function baseQuery()
    {
        return DB::table('users as u')
            ->leftJoin('cities as c', 'c.id', '=', 'u.city_id')
            ->leftJoin('provinces as p', 'p.id', '=', 'u.province_id')
            ->select(
                'u.id', 'u.name', 'u.email', 'u.phone',
                'u.role', 'u.status', 'u.is_verify', 'u.avatar',
                'u.created_at', 'u.updated_at',
                'c.id as city', 'p.id as province'
            );
    }

    /**
     * واکشی دسته‌ای اطلاعات جدول اختصاصی هر نقش برای جلوگیری از N+1 در لیست
     */
    private function loadProvidersMap(Collection $users): array
    {
        $map = [];

        foreach (self::PROVIDER_CONFIG as $role => $cfg) {
            $ids = $users->where('role', $role)->pluck('id')->all();
            if (empty($ids)) {
                continue;
            }

            $rows = DB::table($cfg['table'])
                ->whereIn('user_id', $ids)
                ->get()
                ->keyBy('user_id');

            foreach ($rows as $userId => $row) {
                $map[$userId] = $row;
            }
        }

        return $map;
    }

    private function getProviderRow(string $role, int $userId): ?object
    {
        $cfg = $this->getProviderConfig($role);
        if (!$cfg) {
            return null;
        }

        return DB::table($cfg['table'])->where('user_id', $userId)->first();
    }

    private function formatUser(object $user, ?object $provider = null): array
    {
        $getDocUrl = fn($path) => $path
            ? secure_url('/api/admin/documents/download?path=' . urlencode($path))
            : null;

        $cfg = $this->getProviderConfig($user->role);
        $providerInfo = null;

        if ($cfg) {
            $imageCol    = $cfg['image_col'];
            $nationalCol = $cfg['national_col'];
            $phoneCol    = $cfg['phone_col'];

            $documents = [];
            foreach ($cfg['documents'] as $key => $col) {
                $documents[$key] = $getDocUrl($provider?->{$col} ?? null);
            }

            $providerInfo = [
                'image_url'                 => $provider?->{$imageCol} ?? null,
                'national_code'             => $provider?->{$nationalCol} ?? null,
                'manager_phone'             => $phoneCol ? ($provider?->{$phoneCol} ?? null) : null,
                'is_national_code_verified' => (bool) ($provider?->is_national_code_verified ?? false),
                'medical_code'              => $user->role === 'doctor' ? ($provider?->medical_code ?? null) : ($provider?->manager_medical_code ?? null),
                'document_status'           => $provider?->document_status ?? 'not_uploaded',
                'document_rejection_reason' => $provider?->document_rejection_reason ?? null,
                'documents'                 => $documents,
            ];
        }

        return [
            'id'            => $user->id,
            'name'          => $user->name,
            'email'         => $user->email,
            'phone'         => $user->phone,
            'role'          => $user->role,
            'type'          => $user->role,
            'status'        => $user->status,
            'is_verify'     => (bool) $user->is_verify,
            'isVerified'    => (bool) $user->is_verify,
            'avatar'        => $user->avatar ?? null,
            'city'          => $user->city,
            'province'      => $user->province,
            'created_at'    => $user->created_at,
            'updated_at'    => $user->updated_at,
            // سازگاری کامل با کد فعلی فرانت‌اند برای پزشک + کلید یکپارچه برای همه ۵ نقش
            'doctor_info'   => $user->role === 'doctor' ? $providerInfo : null,
            'provider_info' => $providerInfo,
        ];
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery()->whereNull('u.deleted_at');

        if ($request->filled('name')) {
            $query->where('u.name', 'like', "%{$request->name}%");
        }
        if ($request->filled('phone')) {
            $query->where('u.phone', 'like', "%{$request->phone}%");
        }
        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('u.role', $request->type);
        }
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('u.status', $request->status);
        }
        if ($request->filled('province')) {
            $query->where('p.name', $request->province);
        }
        if ($request->filled('city')) {
            $query->where('c.name', $request->city);
        }

        $query->orderBy('u.created_at', 'DESC');
        $perPage = (int) $request->get('per_page', 8);
        $page    = (int) $request->get('page', 1);

        $total = (clone $query)->count();
        $users = $query->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $providersMap = $this->loadProvidersMap($users);

        return response()->json([
            'success' => true,
            'data'    => [
                'data'         => $users->map(fn($u) => $this->formatUser($u, $providersMap[$u->id] ?? null)),
                'total'        => $total,
                'per_page'     => $perPage,
                'current_page' => $page,
            ],
        ]);
    }

    public function show(int $id)
    {
        $user = $this->baseQuery()->where('u.id', $id)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'کاربر یافت نشد'], 404);
        }

        $provider = $this->getProviderRow($user->role, $user->id);

        return response()->json([
            'success' => true,
            'data'    => $this->formatUser($user, $provider),
        ]);
    }

    /**
     * آپلود عکس پروفایل/لوگو برای هر ۵ نقش ارائه‌دهنده خدمات
     */
    public function uploadDoctorImage(Request $request, $id)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:4096',
        ]);

        $user = $this->baseQuery()->where('u.id', $id)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'کاربر یافت نشد.'], 404);
        }

        $cfg = $this->getProviderConfig($user->role);
        if (!$cfg) {
            return response()->json([
                'success' => false,
                'message' => 'این قابلیت فقط برای ارائه‌دهندگان خدمات فعال است.',
            ], 403);
        }

        $provider = $this->getProviderRow($user->role, (int) $id);
        $imageCol = $cfg['image_col'];
        $path     = $request->file('image')->store('avatars', 'public');

        if (!empty($provider?->{$imageCol}) && Storage::disk('public')->exists($provider->{$imageCol})) {
            Storage::disk('public')->delete($provider->{$imageCol});
        }

        DB::table($cfg['table'])->where('user_id', $id)->update([
            $imageCol            => $path,
            'is_avatar_verified' => 1,
            'updated_at'         => now(),
        ]);

        return response()->json([
            'success'   => true,
            'message'   => 'تصویر با موفقیت آپلود شد.',
            'image_url' => asset('storage/' . $path),
        ]);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            // جدول users
            'name'        => 'sometimes|string|max:100',
            'email'       => 'sometimes|nullable|email',
            'phone'       => 'sometimes|nullable|string',
            'role'        => 'sometimes|string',
            'gender'      => 'sometimes|in:0,1',
            'is_verify'   => 'sometimes|in:0,1',
            'status'      => 'sometimes|in:0,1',
            'province_id' => 'sometimes|exists:provinces,id',
            'city_id'     => 'sometimes|exists:cities,id',

            // جدول اختصاصی نقش (مدارک و احراز هویت)
            'document_status'           => 'sometimes|in:pending,approved,rejected',
            'document_rejection_reason' => 'sometimes|nullable|string',
            'is_national_code_verified' => 'sometimes|boolean',
            'national_code'             => 'sometimes|nullable|string|max:10',
            'manager_national_code'     => 'sometimes|nullable|string|max:10',
            'manager_phone'             => 'sometimes|nullable|string|max:20',
        ]);

        // ۱. آپدیت جدول users
        $userData = collect($data)
            ->only(['name', 'email', 'phone', 'role', 'gender', 'is_verify', 'status', 'city_id', 'province_id'])
            ->toArray();

        if (!empty($userData)) {
            DB::table('users')->where('id', $id)->update(array_merge($userData, ['updated_at' => now()]));
        }

        $user = $this->baseQuery()->where('u.id', $id)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'کاربر یافت نشد'], 404);
        }

        // ۲. آپدیت جدول اختصاصی نقش (doctor_info / labs_info / pharmacies_info / medical_centers_info / beauty_clinic_info)
        $cfg = $this->getProviderConfig($user->role);
        if ($cfg) {
            $providerData = collect($data)
                ->only(['document_status', 'document_rejection_reason', 'is_national_code_verified'])
                ->toArray();

            $nationalCode = $data['national_code'] ?? $data['manager_national_code'] ?? null;
            if (array_key_exists('national_code', $data) || array_key_exists('manager_national_code', $data)) {
                $providerData[$cfg['national_col']] = $nationalCode;
            }

            if ($cfg['phone_col'] && array_key_exists('manager_phone', $data)) {
                $providerData[$cfg['phone_col']] = $data['manager_phone'];
            }

            if (isset($providerData['document_status']) && $providerData['document_status'] === 'approved') {
                $providerData['document_rejection_reason'] = null;
            }

            if (!empty($providerData)) {
                DB::table($cfg['table'])
                    ->where('user_id', $id)
                    ->update(array_merge($providerData, ['updated_at' => now()]));

                if (isset($providerData['document_status']) && in_array($providerData['document_status'], ['approved', 'rejected'])) {
                    $updatedProvider = $this->getProviderRow($user->role, $id);
                    $this->sendDocumentStatusSms(
                        $user,
                        $providerData['document_status'],
                        (bool) ($updatedProvider?->is_national_code_verified ?? false)
                    );
                }
            }
        }

        $freshUser     = $this->baseQuery()->where('u.id', $id)->first();
        $freshProvider = $this->getProviderRow($freshUser->role, $id);

        return response()->json([
            'success' => true,
            'data'    => $this->formatUser($freshUser, $freshProvider),
        ]);
    }

    /**
     * فراخوانی سرویس شاهکار (فینوتک) برای تطابق کد ملی و موبایل (برای هر ۵ نقش)
     */
    public function verifyShahkar(Request $request, $userId)
    {
        $request->validate([
            'national_code' => ['required', 'digits:10'],
            'phone'         => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'کاربر مورد نظر یافت نشد.'], 404);
        }

        $cfg      = $this->getProviderConfig($user->role);
        $provider = $cfg ? $this->getProviderRow($user->role, (int) $userId) : null;

        // اولویت شماره موبایل: ۱) ارسالی در درخواست ۲) manager_phone در جدول مرکز ۳) users.phone
        $phone = $request->input('phone');
        if (empty($phone) && $cfg && $cfg['phone_col']) {
            $phone = $provider?->{$cfg['phone_col']} ?? null;
        }
        if (empty($phone)) {
            $phone = $user->phone;
        }

        if (empty($phone)) {
            return response()->json(['success' => false, 'message' => 'شماره موبایل برای استعلام شاهکار ثبت نشده است.'], 422);
        }

        $result = FinnotechService::verifyShahkar($phone, $request->national_code);

        if (!empty($result['success']) && !empty($result['isValid'])) {
            if ($cfg) {
                DB::transaction(function () use ($cfg, $userId, $request, $phone) {
                    $exists = DB::table($cfg['table'])->where('user_id', $userId)->exists();

                    $payload = [
                        $cfg['national_col']        => $request->national_code,
                        'is_national_code_verified' => 1,
                        'updated_at'                => now(),
                    ];

                    if ($cfg['phone_col']) {
                        $payload[$cfg['phone_col']] = $phone;
                    }

                    if ($exists) {
                        DB::table($cfg['table'])->where('user_id', $userId)->update($payload);
                    } else {
                        DB::table($cfg['table'])->insert(array_merge($payload, [
                            'user_id'    => $userId,
                            'created_at' => now(),
                        ]));
                    }
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'تطابق شماره موبایل و کد ملی با موفقیت تأیید شد.',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'عدم انطباق شماره موبایل و کد ملی در سامانه شاهکار.',
        ], 400);
    }

    /**
     * رد مدارک برای هر ۵ نقش
     */
    public function rejectDocuments(Request $request, $userId)
    {
        $request->validate([
            'reason' => 'required|string|min:3|max:1000',
        ], [
            'reason.required' => 'درج علت رد مدارک الزامی است.',
            'reason.min'      => 'علت رد مدارک باید حداقل ۳ کاراکتر باشد.',
        ]);

        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'کاربر یافت نشد.'], 404);
        }

        $cfg = $this->getProviderConfig($user->role);
        if (!$cfg) {
            return response()->json(['success' => false, 'message' => 'این نقش دارای بخش مدارک نیست.'], 422);
        }

        $provider = $this->getProviderRow($user->role, (int) $userId);
        if (!$provider) {
            return response()->json(['success' => false, 'message' => 'اطلاعات تکمیلی این کاربر یافت نشد.'], 404);
        }

        DB::table($cfg['table'])
            ->where('user_id', $userId)
            ->update([
                'document_status'           => 'rejected',
                'document_rejection_reason' => trim($request->input('reason')),
                'status'                    => 0,
                'updated_at'                => now(),
            ]);

        $this->sendDocumentStatusSms($user, 'rejected', false);

        return response()->json([
            'success' => true,
            'message' => 'مدارک با موفقیت رد شد و علت رد ثبت گردید.',
        ]);
    }

    public function destroy(int $id)
    {
        DB::table('users')->where('id', $id)->update(['deleted_at' => now()]);
        return response()->json(['success' => true]);
    }

    public function bulkStatus(Request $request)
    {
        $request->validate(['ids' => 'required|array', 'ids.*' => 'integer', 'status' => 'required|in:0,1']);
        DB::table('users')->whereIn('id', $request->ids)->update(['status' => $request->status, 'updated_at' => now()]);
        return response()->json(['success' => true]);
    }

    public function bulkDelete(Request $request)
    {
        $request->validate(['ids' => 'required|array', 'ids.*' => 'integer']);
        DB::table('users')->whereIn('id', $request->ids)->update(['deleted_at' => now()]);
        return response()->json(['success' => true]);
    }

    public function previewDocument(Request $request)
    {
        $path = $request->query('path');

        // جلوگیری از Path Traversal
        if (
            !$path
            || str_contains($path, '..')
            || str_contains($path, "\0")
            || str_starts_with($path, '/')
            || !Storage::disk('local')->exists($path)
        ) {
            return response()->json(['success' => false, 'message' => 'فایل یافت نشد یا حذف شده است.'], 404);
        }

        $file     = Storage::disk('local')->path($path);
        $mimeType = Storage::disk('local')->mimeType($path);

        return response()->file($file, [
            'Content-Type'                  => $mimeType,
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    /**
     * ارسال پیامک تأیید یا رد مدارک از طریق کاوه‌نگار
     */
    private function sendDocumentStatusSms(object $user, string $status, bool $isNationalCodeVerified): void
    {
        if (empty($user->phone)) {
            return;
        }

        try {
            $api = new KavenegarApi(env('KAVENEGAR_API_KEY'));

            $parts     = preg_split('/\s+/u', trim($user->name ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $firstName = $parts[0] ?? 'همکار';
            array_shift($parts);
            $lastName  = !empty($parts) ? implode('', $parts) : 'گرامی';

            if ($status === 'approved' && $isNationalCodeVerified) {
                $api->VerifyLookup($user->phone, $firstName, $lastName, null, 'medira-doctor-approve', 'sms');
            } elseif ($status === 'rejected') {
                $api->VerifyLookup($user->phone, $firstName, $lastName, null, 'medira-doctor-deny', 'sms');
            }
        } catch (\Exception $e) {
            Log::error("Kavenegar SMS Error for User {$user->id}: " . $e->getMessage());
        }
    }
}
