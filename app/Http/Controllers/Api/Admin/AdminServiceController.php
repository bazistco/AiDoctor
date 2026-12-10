<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class AdminServiceController extends Controller
{
    /**
     * لیست سفید جداول زیرمجموعه مجاز (برای امنیت و جلوگیری از دسترسی به جداول سیستمی)
     * ساختار: 'نام_جدول' => 'پوشه_آپلود_تصویر'
     */
    private const ALLOWED_SUB_TABLES = [
        'beauty_service_packs' => 'beauty_services',
        // در آینده جداول زیرمجموعه سایر سرویس‌ها را اینجا اضافه کنید:
        // 'lab_service_packs' => 'lab_services',
    ];

    /**
     * لیست سرویس‌های اصلی به همراه تعداد زیرسرویس‌ها
     */
    public function index()
    {
        $services = DB::table('service_types')
            ->orderByDesc('id')
            ->get()
            ->map(function ($service) {
                $subCount = 0;

                if ($this->isValidSubTable($service->sub_table_name)) {
                    $subCount = DB::table($service->sub_table_name)->count();
                }

                $service->has_sub_services = $this->isValidSubTable($service->sub_table_name);
                $service->sub_services_count = $subCount;

                return $service;
            });

        return response()->json([
            'status' => 'success',
            'data' => $services,
            'allowed_sub_tables' => array_keys(self::ALLOWED_SUB_TABLES),
        ]);
    }

    /**
     * ایجاد سرویس اصلی جدید
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'service_key' => 'required|string|max:100|unique:service_types,service_key',
            'description' => 'nullable|string',
            'sub_table_name' => 'nullable|string|max:100',
        ]);

        $subTable = $validated['sub_table_name'] ?? null;
        if ($subTable && !$this->isValidSubTable($subTable)) {
            return response()->json([
                'status' => 'error',
                'message' => 'نام جدول زیرمجموعه معتبر یا مجاز نیست.'
            ], 422);
        }

        $id = DB::table('service_types')->insertGetId([
            'name' => $validated['name'],
            'service_key' => $validated['service_key'],
            'description' => $validated['description'] ?? null,
            'sub_table_name' => $subTable,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => ['id' => $id]
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        if ($request->has('status')) {
            DB::table('service_types')
                ->where('id', $id)
                ->update([
                    'status' => $request->boolean('status') ? 1 : 0,
                    'updated_at' => now()
                ]);
        }

        return response()->json(['status' => 'success']);
    }

    public function destroy($id)
    {
        DB::table('service_types')->where('id', $id)->delete();
        return response()->json(['status' => 'success']);
    }

    // =========================================================================
    // متدهای مدیریت زیرسرویس‌ها (داینامیک بر اساس ستون sub_table_name)
    // =========================================================================

    /**
     * دریافت لیست زیرسرویس‌های یک سرویس اصلی (مثلاً beauty_service_packs برای سرویس زیبایی)
     */
    public function subServicesIndex($id)
    {
        $resolved = $this->resolveParentAndTable($id);
        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        [$service, $table] = $resolved;

        $items = DB::table($table)
            ->orderByDesc('id')
            ->get()
            ->map(function ($item) {
                $item->status = (bool) $item->status;
                $item->image_url = $this->resolveImageUrl($item->image ?? null);
                return $item;
            });

        return response()->json([
            'status' => 'success',
            'service' => $service,
            'table' => $table,
            'data' => $items,
        ]);
    }

    /**
     * افزودن زیرسرویس جدید (با پشتیبانی از آپلود فایل تصویر یا لینک مستقیم)
     */
    public function subServicesStore(Request $request, $id)
    {
        $resolved = $this->resolveParentAndTable($id);
        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        [$service, $table] = $resolved;

        $request->validate([
            'name' => 'required|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'image_url' => 'nullable|url|max:500',
            'status' => 'nullable|boolean',
        ]);

        $imagePath = null;
        $uploadDir = self::ALLOWED_SUB_TABLES[$table] ?? 'sub_services';

        if ($request->hasFile('image')) {
            // ذخیره دقیقاً با همان الگوی فعلی: beauty_services/<hash>.png
            $imagePath = $request->file('image')->store($uploadDir, 'public');
        } elseif ($request->filled('image_url')) {
            $imagePath = $request->input('image_url');
        }

        $subId = DB::table($table)->insertGetId([
            'name' => $request->input('name'),
            'image' => $imagePath,
            'status' => $request->has('status') ? ($request->boolean('status') ? 1 : 0) : 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $created = DB::table($table)->where('id', $subId)->first();
        $created->status = (bool) $created->status;
        $created->image_url = $this->resolveImageUrl($created->image ?? null);

        return response()->json([
            'status' => 'success',
            'data' => $created,
        ], 201);
    }

    /**
     * تغییر وضعیت فعال/غیرفعال یک زیرسرویس
     */
    public function subServicesUpdateStatus(Request $request, $id, $subId)
    {
        $resolved = $this->resolveParentAndTable($id);
        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        [, $table] = $resolved;

        if ($request->has('status')) {
            DB::table($table)
                ->where('id', $subId)
                ->update([
                    'status' => $request->boolean('status') ? 1 : 0,
                    'updated_at' => now(),
                ]);
        }

        return response()->json(['status' => 'success']);
    }

    /**
     * حذف زیرسرویس (به همراه حذف فایل تصویر محلی در صورت وجود)
     */
    public function subServicesDestroy($id, $subId)
    {
        $resolved = $this->resolveParentAndTable($id);
        if (isset($resolved['error'])) {
            return $resolved['error'];
        }

        [, $table] = $resolved;

        $item = DB::table($table)->where('id', $subId)->first();
        if (!$item) {
            return response()->json([
                'status' => 'error',
                'message' => 'زیرسرویس مورد نظر یافت نشد.'
            ], 404);
        }

        // اگر تصویر محلی است (لینک خارجی نیست)، از استوریج هم پاک شود
        if (!empty($item->image) && !str_starts_with($item->image, 'http://') && !str_starts_with($item->image, 'https://')) {
            Storage::disk('public')->delete($item->image);
        }

        DB::table($table)->where('id', $subId)->delete();

        return response()->json(['status' => 'success']);
    }

    // =========================================================================
    // توابع کمکی (Helpers)
    // =========================================================================

    private function isValidSubTable(?string $tableName): bool
    {
        if (empty($tableName)) {
            return false;
        }

        return array_key_exists($tableName, self::ALLOWED_SUB_TABLES)
            && Schema::hasTable($tableName);
    }

    private function resolveParentAndTable($serviceId): array
    {
        $service = DB::table('service_types')->where('id', $serviceId)->first();

        if (!$service) {
            return [
                'error' => response()->json([
                    'status' => 'error',
                    'message' => 'سرویس اصلی یافت نشد.'
                ], 404)
            ];
        }

        if (!$this->isValidSubTable($service->sub_table_name)) {
            return [
                'error' => response()->json([
                    'status' => 'error',
                    'message' => 'برای این سرویس جدول زیرمجموعه معتبری تعریف نشده است.'
                ], 400)
            ];
        }

        return [$service, $service->sub_table_name];
    }

    private function resolveImageUrl(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return asset('storage/' . ltrim($path, '/'));
    }
}
