<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UserManagementController extends Controller
{
    private function resolveImageUrl(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        return str_starts_with($path, 'http')
            ? $path
            : 'https://api.mediraai.com/storage/' . ltrim($path, '/');
    }

    private function baseQuery()
    {
        return DB::table('users as u')
            ->join('cities as c', 'c.id', '=', 'u.city_id')
            ->join('provinces as p', 'p.id', '=', 'u.province_id')
            ->leftJoin('doctor_info as di', 'di.user_id', '=', 'u.id')
            ->leftJoin('beauty_clinic_info as bci', 'bci.user_id', '=', 'u.id')
            ->leftJoin('medical_centers_info as mci', 'mci.user_id', '=', 'u.id')
            ->leftJoin('labs_info as li', 'li.user_id', '=', 'u.id')
            ->leftJoin('pharmacies_info as pha', 'pha.user_id', '=', 'u.id')
            ->select(
                'u.id',
                'u.name',
                'u.email',
                'u.phone',
                'u.role',
                'u.status',
                'u.is_verify',
                'u.avatar',
                'u.created_at',
                'u.updated_at',
                'c.id as city',
                'p.id as province',

                // پزشک (doctor_info)
                'di.document_status as doctor_document_status',
                'di.document_rejection_reason as doctor_rejection_reason',
                'di.national_code',
                'di.is_national_code_verified',
                'di.medical_code',
                'di.is_avatar_verified as doctor_avatar_verified',
                'di.image_url as doctor_image_url',
                'di.national_card_image',
                'di.medical_council_card_image',
                'di.clinic_license_image',

                // کلینیک زیبایی (beauty_clinic_info)
                'bci.image as beauty_image',
                'bci.is_avatar_verified as beauty_avatar_verified',
                'bci.document_status as beauty_document_status',
                'bci.document_rejection_reason as beauty_rejection_reason',
                'bci.address as beauty_address',
                'bci.phone as beauty_phone',

                // مراکز درمانی، پرستاری و داروخانه (medical_centers_info)
                'mci.image as mc_image',
                'mci.is_avatar_verified as mc_avatar_verified',
                'mci.document_status as mc_document_status',
                'mci.document_rejection_reason as mc_rejection_reason',
                'mci.address as mc_address',
                'mci.coverage_description as mc_coverage_description',
                'mci.coverage_radius as mc_coverage_radius',

                // آزمایشگاه (labs_info)
                'li.image as lab_image',
                'li.is_avatar_verified as lab_avatar_verified',
                'li.document_status as lab_document_status',
                'li.document_rejection_reason as lab_rejection_reason',
                'li.license_number as lab_license_number',
                'li.technical_manager as lab_technical_manager',
                'li.address as lab_address',

                // داروخانه (pharmacies_info)
                'pha.image as pha_image',
                'pha.is_avatar_verified as pha_avatar_verified',
                'pha.document_status as pha_document_status',
                'pha.document_rejection_reason as pha_rejection_reason',
                'pha.manager_medical_code as pha_manager_medical_code',
                'pha.address as pha_address'
            );
    }

    private function formatUser(object $user): array
    {
        $getDocUrl = fn($path) => $path
            ? secure_url('/api/admin/documents/download?path=' . urlencode($path))
            : null;

        $beautyImageUrl = $this->resolveImageUrl($user->beauty_image ?? null);
        $mcImageUrl     = $this->resolveImageUrl($user->mc_image ?? null);
        $labImageUrl    = $this->resolveImageUrl($user->lab_image ?? null);
        $phaImageUrl    = $this->resolveImageUrl($user->pha_image ?? null);

        $displayAvatar = match ($user->role) {
            'doctor'                   => $user->doctor_image_url ?? $user->avatar,
            'beauty_clinic'            => $beautyImageUrl ?? $user->avatar,
            'medical_center'=> $mcImageUrl ?? $user->avatar,
            'pharmacy' => $phaImageUrl ?? $user->avatar,
            'lab'                      => $labImageUrl ?? $user->avatar,
            default                    => $user->avatar,
        };

        $documentStatus = match ($user->role) {
            'doctor'                     => $user->doctor_document_status ?? 'not_uploaded',
            'beauty_clinic'              => $user->beauty_document_status ?? 'not_uploaded',
            'medical_center' => $user->mc_document_status ?? 'not_uploaded',
            'pharmacy' => $user->pha_document_status ?? 'not_uploaded',
            'lab'                        => $user->lab_document_status ?? 'not_uploaded',
            default                      => null,
        };

        $isAvatarVerified = match ($user->role) {
            'doctor'                     => (bool) ($user->doctor_avatar_verified ?? false),
            'beauty_clinic'              => (bool) ($user->beauty_avatar_verified ?? false),
            'medical_center' => (bool) ($user->mc_avatar_verified ?? false),
            'pharmacy' => (bool) ($user->pha_avatar_verified ?? false),
            'lab'                        => (bool) ($user->lab_avatar_verified ?? false),
            default                      => false,
        };

        $medicalCenterPayload = [
            'image_url'                 => $mcImageUrl,
            'is_avatar_verified'        => (bool) ($user->mc_avatar_verified ?? false),
            'document_status'           => $user->mc_document_status ?? 'not_uploaded',
            'document_rejection_reason' => $user->mc_rejection_reason ?? null,
            'address'                   => $user->mc_address ?? null,
            'coverage_description'      => $user->mc_coverage_description ?? null,
            'coverage_radius'           => $user->mc_coverage_radius ?? null,
        ];

        $pharmacyPayload = [
            'image_url'                 => $phaImageUrl,
            'is_avatar_verified'        => (bool) ($user->pha_avatar_verified ?? false),
            'document_status'           => $user->pha_document_status ?? 'not_uploaded',
            'document_rejection_reason' => $user->pha_rejection_reason ?? null,
            'license_number'            => $user->pha_manager_medical_code ?? null,
            'manager_medical_code'      => $user->pha_manager_medical_code ?? null,
            'address'                   => $user->pha_address ?? null,
        ] ;

        return [
            'id'                 => $user->id,
            'name'               => $user->name,
            'email'              => $user->email,
            'phone'              => $user->phone,
            'role'               => $user->role,
            'type'               => $user->role,
            'status'             => $user->status,
            'is_verify'          => (bool) $user->is_verify,
            'isVerified'         => (bool) $user->is_verify,
            'avatar'             => $displayAvatar,
            'document_status'    => $documentStatus,
            'is_avatar_verified' => $isAvatarVerified,
            'city'               => $user->city,
            'province'           => $user->province,
            'created_at'         => $user->created_at,
            'updated_at'         => $user->updated_at,

            'doctor_info' => $user->role === 'doctor' ? [
                'national_code'             => $user->national_code,
                'is_national_code_verified' => (bool) $user->is_national_code_verified,
                'medical_code'              => $user->medical_code,
                'document_status'           => $user->doctor_document_status ?? 'not_uploaded',
                'document_rejection_reason' => $user->doctor_rejection_reason,
                'is_avatar_verified'        => (bool) $user->doctor_avatar_verified,
                'documents' => [
                    'national_card'        => $getDocUrl($user->national_card_image),
                    'medical_council_card' => $getDocUrl($user->medical_council_card_image),
                    'clinic_license'       => $getDocUrl($user->clinic_license_image),
                ],
            ] : null,

            'beauty_clinic_info' => $user->role === 'beauty_clinic' ? [
                'image_url'                 => $beautyImageUrl,
                'is_avatar_verified'        => (bool) $user->beauty_avatar_verified,
                'document_status'           => $user->beauty_document_status ?? 'not_uploaded',
                'document_rejection_reason' => $user->beauty_rejection_reason ?? null,
                'address'                   => $user->beauty_address,
                'phone'                     => $user->beauty_phone,
            ] : null,

            'medical_center_info' => $user->role === 'medical_center' ? $medicalCenterPayload : null,

            'pharmacy_info' => $user->role === 'pharmacy' ? $pharmacyPayload : null,

            'lab_info' => $user->role === 'lab' ? [
                'image_url'                 => $labImageUrl,
                'is_avatar_verified'        => (bool) ($user->lab_avatar_verified ?? false),
                'document_status'           => $user->lab_document_status ?? 'not_uploaded',
                'document_rejection_reason' => $user->lab_rejection_reason ?? null,
                'license_number'            => $user->lab_license_number ?? null,
                'technical_manager'         => $user->lab_technical_manager ?? null,
                'address'                   => $user->lab_address ?? null,
            ] : null,
        ];
    }


    public function pendingDoctors(Request $request)
    {
        $perPage      = (int) $request->input('per_page', 15);
        $statusFilter = $request->input('status_filter', 'action_required');
        $roleFilter   = $request->input('role_filter', 'all');

        /**
         * پیکربندی ستون‌های بررسی مدارک و عکس برای هر نقش
         * doc_status_col: ستون وضعیت مدارک (اگر نقشی مدارک ندارد null بگذارید)
         * image_col: ستون آدرس تصویر پروفایل
         * avatar_verified_col: ستون تایید تصویر پروفایل
         * national_code_col: ستون کد ملی برای جستجو (در صورت وجود)
         */
        $roleConfigs = [
            'doctor' => [
                'doc_status_col'      => 'di.document_status',
                'image_col'           => 'di.image_url',
                'avatar_verified_col' => 'di.is_avatar_verified',
                'national_code_col'   => 'di.national_code',
            ],
            'beauty_clinic' => [
                'doc_status_col'      => 'bci.document_status', // اگر فعلاً ستون ندارد، null بگذارید
                'image_col'           => 'bci.image',
                'avatar_verified_col' => 'bci.is_avatar_verified',
                'national_code_col'   => null,
            ],
            'medical_center' => [
                'doc_status_col'      => 'mci.document_status', // اگر فعلاً ستون ندارد، null بگذارید
                'image_col'           => 'mci.image',
                'avatar_verified_col' => 'mci.is_avatar_verified',
                'national_code_col'   => null,
            ],
            'pharmacy' => [
                'doc_status_col'      => 'pha.document_status', // چون در medical_centers_info ذخیره می‌شود
                'image_col'           => 'pha.image',
                'avatar_verified_col' => 'pha.is_avatar_verified',
                'national_code_col'   => null,
            ],
            'lab' => [
                'doc_status_col'      => 'li.document_status',  // اگر فعلاً ستون ندارد، null بگذارید
                'image_col'           => 'li.image',
                'avatar_verified_col' => 'li.is_avatar_verified',
                'national_code_col'   => null,
            ],
        ];


        // انتخاب نقش‌های فعال بر اساس role_filter
        if ($roleFilter === 'all') {
            $activeRoles = $roleConfigs;
        } elseif (isset($roleConfigs[$roleFilter])) {
            $activeRoles = [$roleFilter => $roleConfigs[$roleFilter]];
        } else {
            $activeRoles = [];
        }

        $query = $this->baseQuery()
            ->where(function ($root) use ($activeRoles, $statusFilter) {
                $hasAnyCondition = false;

                foreach ($activeRoles as $role => $cfg) {
                    $docCol      = $cfg['doc_status_col'];
                    $imgCol      = $cfg['image_col'];
                    $verifiedCol = $cfg['avatar_verified_col'];
                    $hasDocs     = !empty($docCol);

                    // اگر این نقش بخش مدارک ندارد و فیلتر فقط روی مدارک است، رد شود
                    if (!$hasDocs && in_array($statusFilter, ['pending', 'not_uploaded'], true)) {
                        continue;
                    }

                    $hasAnyCondition = true;

                    $root->orWhere(function ($roleQ) use ($role, $docCol, $imgCol, $verifiedCol, $hasDocs, $statusFilter) {
                        $roleQ->where('u.role', $role)
                            ->where(function ($q) use ($docCol, $imgCol, $verifiedCol, $hasDocs, $statusFilter) {
                                if ($statusFilter === 'all') {
                                    if ($hasDocs) {
                                        $q->whereIn($docCol, ['not_uploaded', 'pending', 'rejected'])
                                            ->orWhereNull($docCol)
                                            ->orWhere(function ($avatarSub) use ($imgCol, $verifiedCol) {
                                                $avatarSub->whereNotNull($imgCol)
                                                    ->where($imgCol, '<>', '')
                                                    ->where(function ($inner) use ($verifiedCol) {
                                                        $inner->where($verifiedCol, false)
                                                            ->orWhereNull($verifiedCol);
                                                    });
                                            });
                                    } else {
                                        $q->where($verifiedCol, false)
                                            ->orWhereNull($verifiedCol);
                                    }
                                } elseif ($statusFilter === 'not_uploaded') {
                                    $q->where($docCol, 'not_uploaded')
                                        ->orWhereNull($docCol);
                                } elseif ($statusFilter === 'pending') {
                                    $q->where($docCol, 'pending');
                                } elseif ($statusFilter === 'avatar_unverified') {
                                    $q->whereNotNull($imgCol)
                                        ->where($imgCol, '<>', '')
                                        ->where(function ($sub) use ($verifiedCol) {
                                            $sub->where($verifiedCol, false)
                                                ->orWhereNull($verifiedCol);
                                        });
                                } else {
                                    // حالت پیش‌فرض: action_required
                                    if ($hasDocs) {
                                        $q->where($docCol, 'pending')
                                            ->orWhere(function ($sub) use ($imgCol, $verifiedCol) {
                                                $sub->whereNotNull($imgCol)
                                                    ->where($imgCol, '<>', '')
                                                    ->where(function ($avatarQ) use ($verifiedCol) {
                                                        $avatarQ->where($verifiedCol, false)
                                                            ->orWhereNull($verifiedCol);
                                                    });
                                            });
                                    } else {
                                        $q->whereNotNull($imgCol)
                                            ->where($imgCol, '<>', '')
                                            ->where(function ($sub) use ($verifiedCol) {
                                                $sub->where($verifiedCol, false)
                                                    ->orWhereNull($verifiedCol);
                                            });
                                    }
                                }
                            });
                    });
                }

                // جلوگیری از برگرداندن کل جدول در صورت نبود شرط معتبر
                if (!$hasAnyCondition) {
                    $root->whereRaw('1 = 0');
                }
            });

        // جستجو (نام، شماره تماس و کد ملی نقش‌هایی که ستون کد ملی دارند)
        if ($search = $request->input('search')) {
            $nationalCodeCols = array_values(array_filter(
                array_column($activeRoles, 'national_code_col')
            ));

            $query->where(function ($q) use ($search, $nationalCodeCols) {
                $q->where('u.name', 'like', "%{$search}%")
                    ->orWhere('u.phone', 'like', "%{$search}%");

                foreach ($nationalCodeCols as $ncCol) {
                    $q->orWhere($ncCol, 'like', "%{$search}%");
                }
            });
        }

        if ($phone = $request->input('phone')) {
            $query->where('u.phone', 'like', "%{$phone}%");
        }

        if ($province = $request->input('province')) {
            $query->where('p.name', $province);
        }

        if ($city = $request->input('city')) {
            $query->where('c.name', $city);
        }

        // اولویت‌بندی داینامیک: ۱) مدارک pending  ۲) عکس تاییدنشده  ۳) سایر موارد
        $pendingDocConditions   = [];
        $unverifiedAvatarConds  = [];

        foreach ($activeRoles as $role => $cfg) {
            if (!empty($cfg['doc_status_col'])) {
                $pendingDocConditions[] = "(u.role = '{$role}' AND {$cfg['doc_status_col']} = 'pending')";
            }
            $unverifiedAvatarConds[] = "(u.role = '{$role}' AND ({$cfg['avatar_verified_col']} = 0 OR {$cfg['avatar_verified_col']} IS NULL))";
        }

        if (!empty($pendingDocConditions) || !empty($unverifiedAvatarConds)) {
            $caseParts = [];
            if (!empty($pendingDocConditions)) {
                $caseParts[] = 'WHEN ' . implode(' OR ', $pendingDocConditions) . ' THEN 1';
            }
            if (!empty($unverifiedAvatarConds)) {
                $caseParts[] = 'WHEN ' . implode(' OR ', $unverifiedAvatarConds) . ' THEN 2';
            }

            $query->orderByRaw('CASE ' . implode(' ', $caseParts) . ' ELSE 3 END ASC');
        }

        $query->orderBy('u.id', 'desc');

        $temp=$query;
        $paginated = $query->paginate($perPage);

        $formattedData = collect($paginated->items())->map(function ($row) {
            return $this->formatUser($row);
        });

        return response()->json([
            'success' => true,
            'data'    => $formattedData,
            'sql' =>$temp->toRawSql(),
            'meta'    => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ],
        ]);
    }


    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'firstName' => 'required|string|max:255',
            'lastName'  => 'required|string|max:255',
            'phone'     => 'required|string|size:11|unique:users,phone|regex:/^09[0-9]{9}$/',
            'province'  => 'required|string|max:100',
            'city'      => 'required|string|max:100',
            'status'    => 'required|in:active,inactive,blocked',
            'type'      => 'required|in:patient,doctor,pharmacy,lab,nurse,medical_center,beauty_clinic',
            'details'   => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {
            $province = DB::table('provinces')->where('name', $request->province)->first();
            $city = DB::table('cities')
                ->where('name', $request->city)
                ->where('province_id', $province->id ?? null)
                ->first();

            if (!$province || !$city) {
                return response()->json([
                    'success' => false,
                    'message' => 'استان یا شهر معتبر نیست.'
                ], 400);
            }

            $statusMap = [
                'active'   => 1,
                'inactive' => 0,
                'blocked'  => 2,
            ];

            $roleMap = [
                'patient'        => 'patient',
                'doctor'         => 'doctor',
                'pharmacy'       => 'pharmacy',
                'lab'            => 'lab',
                'nurse'          => 'medical_center',
                'medical_center' => 'medical_center',
                'beauty_clinic'  => 'beauty_clinic',
            ];

            $details = $request->details ?? [];
            $fullName = trim($request->firstName . ' ' . $request->lastName);

            // اگر برای کلینیک زیبایی نام مرکز در details وارد شده بود، به‌عنوان نام کاربر ثبت شود
            $userDisplayName = ($request->type === 'beauty_clinic' && !empty($details['clinicName']))
                ? trim($details['clinicName'])
                : $fullName;

            $userId = DB::table('users')->insertGetId([
                'name'        => $userDisplayName,
                'phone'       => $request->phone,
                'password'    => Hash::make($request->phone),
                'role'        => $roleMap[$request->type],
                'status'      => $statusMap[$request->status],
                'is_verify'   => 0,
                'province_id' => $province->id,
                'city_id'     => $city->id,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            // ساخت کیف پول برای همه کاربران
            DB::table('wallets')->insert([
                'user_id'    => $userId,
                'balance'    => 0,
                'version'    => 0,
                'deleted_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            switch ($request->type) {
                case 'doctor':
                    $this->createDoctorInfo(
                        $userId,
                        $fullName,
                        $details,
                        $request->province,
                        $request->city
                    );
                    break;

                case 'lab':
                    $this->createLabInfo($userId, $fullName, $details);
                    break;

                case 'pharmacy':
                case 'nurse':
                case 'medical_center':
                    $this->createMedicalCenterInfo($userId, $fullName, $details);
                    break;

                case 'beauty_clinic':
                    $this->createBeautyClinicInfo($userId, $userDisplayName, $request->phone, $details);
                    break;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'کاربر با موفقیت ایجاد شد.',
                'data'    => [
                    'id'    => $userId,
                    'phone' => $request->phone,
                ]
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'خطا در ایجاد کاربر: ' . $e->getMessage()
            ], 500);
        }
    }

    private function createDoctorInfo($userId, $name, $details, $province, $city)
    {
        $specialtyId = $details['specialty_id'] ?? null;

        if (!$specialtyId) {
            throw new \Exception('specialty_id برای دکتر الزامی است.');
        }

        DB::table('doctor_info')->insert([
            'user_id'        => $userId,
            'name'           => $name,
            'bio'            => $details['bio'] ?? null,
            'specialty_id'   => $specialtyId,
            'visit_price'    => $details['visit_price'] ?? 7000000,
            'experience'     => $details['experience'] ?? null,
            'address'        => $details['address'] ?? null,
            'phone'          => $details['phone'] ?? null,
            'medical_code'   => $details['medical_code'] ?? null,
            'rank'           => $details['rank'] ?? null,
            'image_url'      => $details['image_url'] ?? 'https://www.tarhdokan.com/wp-content/uploads/2020/07/doctor-1-1.jpg',
            'lat'            => $details['lat'] ?? null,
            'lng'            => $details['lng'] ?? null,
            'province'       => $province,
            'city'           => $city,
            'is_vip'         => 0,
            'rating'         => 0.0,
            'visit_count'    => 0,
            'appointments'   => 0,
            'reviews'        => 0,
            'recommendation' => 0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    private function createLabInfo($userId, $name, $details)
    {
        $slug = Str::slug($name . '-' . $userId);

        DB::table('labs_info')->insert([
            'user_id'           => $userId,
            'name'              => $name,
            'slug'              => $slug,
            'license_number'    => $details['license_number'] ?? null,
            'technical_manager' => $details['technical_manager'] ?? null,
            'work_hours'        => $details['work_hours'] ?? null,
            'min_order_amount'  => $details['min_order_amount'] ?? 0,
            'status'            => 1,
            'address'           => $details['address'] ?? null,
            'lat'               => $details['lat'] ?? null,
            'lng'               => $details['lng'] ?? null,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);
    }

    private function createMedicalCenterInfo($userId, $name, $details)
    {
        $slug = Str::slug($name . '-' . $userId);

        DB::table('medical_centers_info')->insert([
            'user_id'              => $userId,
            'name'                 => $name,
            'slug'                 => $slug,
            'status'               => 1,
            'image'                => $details['image'] ?? null,
            'lat'                  => $details['lat'] ?? null,
            'lng'                  => $details['lng'] ?? null,
            'address'              => $details['address'] ?? null,
            'coverage_description' => $details['coverage_description'] ?? null,
            'coverage_radius'      => $details['coverage_radius'] ?? null,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    private function createBeautyClinicInfo($userId, $clinicName, $defaultPhone, $details)
    {
        $slugBase = Str::slug($clinicName) ?: 'beauty-clinic';
        $slug     = "{$slugBase}-{$userId}";

        DB::table('beauty_clinic_info')->insert([
            'user_id'            => $userId,
            'slug'               => $slug,
            'phone'              => $details['phone'] ?? $defaultPhone,
            'work_hours'         => $details['workHours'] ?? ($details['work_hours'] ?? null),
            'address'            => $details['address'] ?? null,
            'description'        => $details['description'] ?? null,
            'lat'                => $details['lat'] ?? null,
            'lng'                => $details['lng'] ?? null,
            'image'              => $details['image'] ?? null,
            'is_avatar_verified' => 0,
            'status'             => 1,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }
}
