<?php
// app/Http/Controllers/Owner/Labs/LabRequestController.php

namespace App\Http\Controllers\Api\Owner\Labs;

use App\Http\Controllers\Controller;
use App\Services\Payment\OrderService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class LabRequestController extends Controller
{
    use ApiResponse;


    public function getResults(Request $request)
    {
        $userId = auth()->id();

        $lab = DB::table('labs_info')->where('user_id', $userId)->first();
        if (!$lab) {
            return response()->json(['status' => false, 'message' => 'آزمایشگاه یافت نشد'], 404);
        }

        // واکشی نتایج برای درخواست‌های وضعیت 4
        $results = DB::table('lab_request_results as lrr')
            ->join('users_labs_requests as ulr', 'lrr.lab_request_id', '=', 'ulr.id')
            ->join('lab_request_test_packs as lrtp', 'lrr.lab_request_test_pack_id', '=', 'lrtp.id')
            ->leftJoin('labs_tests as lt', 'lrtp.lab_test_id', '=', 'lt.id')
            // جوین جدید برای دریافت نام دقیق آزمایش از جدول مرجع
            ->leftJoin('test_packs as tp', 'lt.test_pack_id', '=', 'tp.id')
            ->join('users as u', 'ulr.user_id', '=', 'u.id')
            ->where('ulr.lab_id', $lab->user_id)
            ->where('ulr.status', 4) // فقط درخواست‌های تکمیل شده
            ->select(
                'ulr.id as request_id',
                'u.name as patient_name',
                'lrtp.id as test_pack_id',
                'tp.name as test_name', // تغییر به tp.name
                'lrr.id as result_id',
                'lrr.file_path',
                'lrr.file_name',
                'lrr.mime_type',
                'lrr.status',
                'lrr.note',
                'lrr.created_at'
            )
            ->orderBy('lrr.created_at', 'desc')
            ->get();

        // گروه‌بندی بر اساس lab_request_test_pack_id
        $groupedResults = [];
        foreach ($results as $row) {
            $packId = $row->test_pack_id;

            if (!isset($groupedResults[$packId])) {
                $groupedResults[$packId] = [
                    'test_pack_id' => $packId,
                    'test_name' => $row->test_name ?? 'آزمایش نامشخص',
                    'request_id' => $row->request_id,
                    'request_code' =>  'LAB-REQ-'.$row->request_id,
                    'patient_name' => trim($row->patient_name ),
                    'uploaded_at' => $row->created_at,
                    'all_sent' => true,
                    'files' => []
                ];
            }

            if ($row->status == 0) {
                $groupedResults[$packId]['all_sent'] = false;
            }

            $safeUrl = str_starts_with($row->file_path, 'storage/')
                ? 'http://185.222.163.113:7000/' . ltrim($row->file_path, '/')
                : "https://api.mediraai.com/api/owner/lab/lab-requests/results/{$row->result_id}/download";
            ;

            $groupedResults[$packId]['files'][] = [
                'result_id' => $row->result_id,
                'file_url'  => $safeUrl, // تغییر نام کلید به file_url منطقی‌تر است
                'file_name' => $row->file_name,
                'mime_type' => $row->mime_type,
                'status'    => $row->status,
                'note'      => $row->note,
            ];
        }

        return response()->json([
            'status' => true,
            'data' => array_values($groupedResults),
            'message' => 'نتایج با موفقیت دریافت شد'
        ]);
    }

    /**
     * لیست درخواست‌ها برای تقویم و زمان‌بندی (تاریخ میلادی)
     */
    public function schedule(Request $request)
    {
        $labId = $request->lab_id;

        // ۱. واکشی درخواست‌ها به همراه نام بیمار
        $requests = DB::table('users_labs_requests as ulr')
            ->join('users as u', 'u.id', '=', 'ulr.user_id')
            ->where('ulr.lab_id', $labId)
            ->select(
                'ulr.id',
                'ulr.status',
                'ulr.visit_type',
                'ulr.created_at as visit_date', // تاریخ میلادی
                'u.name as user_name'
            )
            ->get();

        if ($requests->isEmpty()) {
            return $this->success([]);
        }

        $requestIds = $requests->pluck('id')->toArray();

        // ۲. واکشی آزمایش‌های مربوط به این درخواست‌ها
        $tests = DB::table('lab_request_test_packs as lrtp')
            ->leftJoin('test_packs as tp', 'tp.id', '=', 'lrtp.lab_test_id')
            ->whereIn('lrtp.lab_request_id', $requestIds)
            ->select('lrtp.lab_request_id', 'tp.name')
            ->get()
            ->groupBy('lab_request_id');

        // ۳. مپ کردن داده‌ها (ارسال تاریخ به صورت میلادی)
        $mappedData = $requests->map(function ($req) use ($tests) {

            // استخراج بخش تاریخ (بدون ساعت) به فرمت YYYY-MM-DD
            $gregorianDate = \Carbon\Carbon::parse($req->visit_date)->format('Y-m-d');

            $requestTests = $tests->get($req->id, collect())->map(function($t) {
                return ['name' => $t->name];
            })->values()->all();

            return [
                'id'            => $req->id,
                'patientName'   => $req->user_name ?? 'بدون نام',
                'code'          => $req->id,
                'status'        => (int) $req->status,
                'visit_type'    => (int) $req->visit_type,
                // تاریخ میلادی ارسال می‌شود. فرانت‌اند باید این مقدار را به شمسی تبدیل کند
                'scheduledDate' => $gregorianDate,
                'tests'         => $requestTests,
            ];
        });

        return $this->success($mappedData);
    }

    /**
     * لیست تمام درخواست‌های آزمایشگاه
     */
    public function index(Request $request)
    {
        $labId = $request->lab_id;

        // ۱. کوئری اصلی: فقط واکشی درخواست‌ها، کاربر و نسخه (بدون آزمایش‌ها)
        $query = DB::table('users_labs_requests as ulr')
            ->join('users as u', 'u.id', '=', 'ulr.user_id')
            ->leftJoin('users_prescriptions as up', 'up.id', '=', 'ulr.user_prescription_id')
            ->where(function ($query) use ($labId) {
                $query->where('ulr.lab_id', $labId)
                    ->orWhereNull('ulr.lab_id')->where('ulr.status', '!=', 6);
            })
            ->select(
                'ulr.id as request_id',
                'ulr.visit_type',
                'ulr.status as request_status',
                DB::raw('ulr.total_price / 10 as total_price'),
                'ulr.created_at as request_date',
                'u.id as user_id',
                'u.name as user_name',
                'u.phone as user_phone',
                'up.prescription_type_id',
                'up.details as prescription_details'
            );

        // فیلترها
        if (!is_null($request->query('visit_type'))) {
            $query->where('ulr.visit_type', $request->query('visit_type'));
        }
        if (!is_null($request->query('status'))) {
            $query->where('ulr.status', $request->query('status'));
        }
        if ($request->query('from_date')) {
            $query->where('ulr.created_at', '>=', $request->query('from_date'));
        }
        if ($request->query('to_date')) {
            $query->where('ulr.created_at', '<=', $request->query('to_date'));
        }

        // ۲. اعمال صفحه‌بندی روی درخواست‌های یکتا
        $paginator = $query->orderByDesc('ulr.id')->paginate($request->query('per_page', 50));

        // ۳. استخراج شناسه درخواست‌های موجود در این صفحه
        $requestIds = collect($paginator->items())->pluck('request_id')->toArray();

        if (!empty($requestIds)) {
            // ۴. واکشی آزمایش‌ها فقط برای درخواست‌های همین صفحه و گروه‌بندی بر اساس request_id
            $tests = DB::table('lab_request_test_packs as lrtp')
                ->leftJoin('test_packs as tp', 'tp.id', '=', 'lrtp.lab_test_id')
                ->leftJoin('labs_tests as lt', function ($join) use ($labId) {
                    $join->on('lt.test_pack_id', '=', 'tp.id')
                        ->where('lt.lab_id', '=', $labId);
                })
                ->whereIn('lrtp.lab_request_id', $requestIds)
                ->select(
                    'lrtp.lab_request_id',
                    'tp.id as test_pack_id',
                    'tp.name as test_name',
                    DB::raw('lt.price / 10 as test_price')
                )
                ->get()
                ->groupBy('lab_request_id');

            // ۵. تزریق آزمایش‌ها به آبجکت درخواست
            foreach ($paginator->items() as $item) {
                // دیکد کردن فیلد details نسخه (برای اینکه به جای رشته، تبدیل به آبجکت/آرایه شود)
                if (is_string($item->prescription_details)) {
                    $item->prescription_details = json_decode($item->prescription_details);
                }

                // تخصیص آرایه آزمایش‌ها به درخواست (اگر آزمایشی نداشت آرایه خالی می‌دهد)
                $item->tests = $tests->get($item->request_id, collect())->values()->all();
            }
        }

        return $this->paginated($paginator);
    }



    /**
     * جزئیات یک درخواست + لیست آزمایش‌های آن
     */
    /**
     * جزئیات یک درخواست + لیست آزمایش‌های آن
     */
    /**
     * جزئیات یک درخواست + لیست آزمایش‌های آن
     */
    public function show(Request $request, int $id)
    {
        // دریافت lab_id که توسط میدل‌ور در request قرار گرفته است
        $labId = $request->lab_id;

        // ۱. واکشی اطلاعات اصلی درخواست، بیمار و نسخه
        $labRequest = DB::table('users_labs_requests as ulr')
            ->join('users as u', 'u.id', '=', 'ulr.user_id')
            ->leftJoin('users_prescriptions as up', 'up.id', '=', 'ulr.user_prescription_id')
            ->where('ulr.id', $id)
            ->where(function ($query) use ($labId) {
                // اجازه دسترسی: یا درخواست مال این آزمایشگاه است، یا هنوز آزاد است
                $query->where('ulr.lab_id', $labId)
                    ->orWhereNull('ulr.lab_id');
            })
            ->select(
                'ulr.id',
                'ulr.lab_id',
                'ulr.address_id',
                'ulr.status',
                'ulr.visit_type',
                'ulr.created_at',
                'ulr.total_price',
                'ulr.appointment_date',
                'ulr.shift_type',
                'u.name as patient_name',
                'u.phone as patient_phone',
                'up.id as prescription_id', // دریافت آیدی نسخه برای سیستم امنیتی دانلود
                'up.prescription_type_id',
                'up.details as prescription_details'
            )
            ->first();

        if (!$labRequest) {
            return $this->error('درخواست یافت نشد یا شما دسترسی به این درخواست ندارید.', 404);
        }

        $addressInfo = null;
        if ($labRequest->address_id) {
            $address = DB::table('addresses')->where('id', $labRequest->address_id)->first();
            $addressInfo = $address ? $address->address : null;
        }

        // ۲. واکشی آزمایش‌ها و جوین با جدول نتایج
        // نکته: بررسی کنید که آیا در درخواست‌های با lab_id = null، این کوئری دیتایی برمی‌گرداند یا خیر.
        $tests = DB::table('lab_request_test_packs as lrtp')
            ->join('labs_tests as lt', 'lt.id', '=', 'lrtp.lab_test_id')
            ->join('test_packs as tp', 'tp.id', '=', 'lt.test_pack_id')
            ->leftJoin('lab_request_results as lrr', 'lrr.lab_request_test_pack_id', '=', 'lrtp.id')
            ->where('lrtp.lab_request_id', $id)
            ->where('lt.lab_id', $labId)
            ->select(
                'lrr.id as result_id',
                'lrtp.id as test_pack_id',
                'tp.name',
                'lt.price',
                'lrr.file_path as result_file'
            )
            ->get();

        // استفاده از آدرس داینامیک سیستم به جای هاردکد کردن IP
        $baseUrl = rtrim(config('app.url', url('/')), '/') . '/';

        // پردازش آزمایش‌ها برای ساخت URL کامل نتیجه
        $processedTests = $tests->map(function ($test) use ($baseUrl) {
            $resultFileUrl = null;
            if (!empty($test->result_file) && !empty($test->result_id)) {
                if (str_starts_with($test->result_file, 'storage/')) {
                    $resultFileUrl = $baseUrl . ltrim($test->result_file, '/');
                } else {
                    // تولید لینک ایمن برای نتایج
//                    $resultFileUrl = route('lab.results.download', ['result_id' => $test->result_id]);
                       $resultFileUrl = "https://api.mediraai.com/api/owner/lab/lab-requests/results/{$test->result_id}/download";
                }
            }

            return [
                'test_pack_id' => $test->test_pack_id,
                'name'         => $test->name,
                'price'        => $test->price/10,
                'result_file'  => $resultFileUrl,
            ];
        });

        // ۳. پردازش و آماده‌سازی داده‌های نسخه
        $prescriptionDetails = $labRequest->prescription_details ? json_decode($labRequest->prescription_details) : null;
        $files = [];
        $prescriptionCode = null;
        $prescriptionType = 'none';

        if ($labRequest->prescription_type_id == 2) {
            $prescriptionType = 'digital';
            $prescriptionCode = $prescriptionDetails->code ?? null;
        } elseif ($labRequest->prescription_type_id == 3) {
            $prescriptionType = 'file';

            if (isset($prescriptionDetails->files) && is_array($prescriptionDetails->files)) {
                $files = array_map(function($path) use ($baseUrl, $labRequest) {
                    if (str_starts_with($path, 'http')) {
                        return $path;
                    }

                    if (str_starts_with($path, 'storage/')) {
                        return $baseUrl . ltrim($path, '/');
                    }


                    return "https://api.mediraai.com/api/owner/lab/prescription-file/{$labRequest->prescription_id}/prescriptions/{$path}";
                    // استفاده از روت امن اختصاصی آزمایشگاه (نه بیمار)
                    // آیدی درخواست را می‌فرستیم تا کنترلر مقصد بتواند چک کند آیا این آزمایشگاه مجاز است این فایل را ببیند یا خیر
//                    return route('lab.prescription.download', [
//                        'id' => ,$labRequest->prescription_id,
//                        'fileName' => $path // اگر چند فایل در یک نسخه هست، path فایل را هم می‌فرستیم
//                    ]);

                }, $prescriptionDetails->files);
            }
        }

        $data = [
            'id' => $labRequest->id,
            'address' => $addressInfo,
            'code' => sprintf('LAB-%06d', $labRequest->id),
            'is_assigned' => !is_null($labRequest->lab_id),
            'status' => (int) $labRequest->status,
            'type' => $labRequest->visit_type == 0 ? 'in-person' : 'home' ,
            'appointmentDate' => $labRequest->appointment_date,
            'shiftType' => (int) $labRequest->shift_type,
            'scheduledDate' => $labRequest->created_at,
            'patientName' => $labRequest->patient_name,
            'patientPhone' => $labRequest->patient_phone,
            'prescriptionType' => $prescriptionType,
            'prescriptionCode' => $prescriptionCode,
            'prescriptionFiles' => $files,
            'tests' => $processedTests,
            'totalPrice' => isset($labRequest->total_price)
                ? $labRequest->total_price / 10
                : $tests->sum('price') / 10,

        ];

        return $this->success($data);
    }





    /**
     * پذیرش درخواستی که فاقد آزمایشگاه است (تخصیص به آزمایشگاه فعلی)
     */
    // --- ۲. بروزرسانی متد acceptRequest ---
    public function acceptRequest(Request $request, $id)
    {
        $labId = $request->lab_id;

        $request->validate([
            'appointment_date' => 'required|date',
            'shift_type'       => 'required|integer|in:1,2,3',
        ]);

        DB::beginTransaction();
        try {
            $labRequest = DB::table('users_labs_requests')->where('id', $id)->first();

            if (!$labRequest) return $this->error('درخواست یافت نشد.', 404);
            if (!is_null($labRequest->lab_id) && $labRequest->lab_id != $labId) {
                return $this->error('این درخواست قبلاً توسط آزمایشگاه دیگری پذیرش شده است.', 403);
            }

            // ثبت پذیرش به همراه شیفت و تاریخ
            DB::table('users_labs_requests')->where('id', $id)->update([
                'lab_id'           => $labId,
                'appointment_date' => $request->appointment_date,
                'shift_type'       => $request->shift_type,
                'updated_at'       => now(),
            ]);

            DB::commit();
            return $this->success(null, 'درخواست با موفقیت پذیرش و زمان‌بندی شد.');

        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error('خطا در پذیرش درخواست: ' . $e->getMessage(), 500);
        }
    }

    // --- ۳. متد جدید برای ویرایش زمان‌بندی (آن را به کنترلر اضافه کنید) ---
    /**
     * تغییر زمان‌بندی و شیفت توسط ادمین آزمایشگاه
     */
    public function updateSchedule(Request $request, $id)
    {
        $labId = $request->lab_id;

        $request->validate([
            'appointment_date' => 'required|date',
            'shift_type'       => 'required|integer|in:1,2,3',
        ]);

        DB::beginTransaction();
        try {
            // دریافت درخواست با قفل کردن ردیف برای جلوگیری از تداخل تولید شماره صف
            $labRequest = DB::table('users_labs_requests')
                ->where('id', $id)
                ->where('lab_id', $labId) // بررسی اینکه درخواست متعلق به همین آزمایشگاه است
                ->lockForUpdate()
                ->first();

            if (!$labRequest) {
                DB::rollBack();
                return $this->error('درخواست یافت نشد.', 404);
            }

            // اجازه ویرایش فقط در وضعیت‌های 0، 1 و 2 (تا قبل از اعلام نتیجه)
            if ($labRequest->status > 2) {
                DB::rollBack();
                return $this->error('در این مرحله از درخواست، امکان تغییر زمان‌بندی وجود ندارد.', 403);
            }

            // داده‌های پیش‌فرض برای آپدیت
            $updateData = [
                'appointment_date' => $request->appointment_date,
                'shift_type'       => $request->shift_type,
                'updated_at'       => now(),
            ];

            // اگر وضعیت 2 (در انتظار نمونه‌گیری) باشد، باید قوانین چک شده و شماره صف جدید تولید شود
            if ($labRequest->status == 2) {
                $redisKey = "lab_rules_config:{$labId}";
                $rulesJson = \Illuminate\Support\Facades\Redis::get($redisKey);

                if (!$rulesJson) {
                    throw new \Exception('تنظیمات شیفت‌ها برای این آزمایشگاه یافت نشد.');
                }
                $rules = json_decode($rulesJson, true);

                // ۱) چک روز فعال
                $dayOfWeek = \Carbon\Carbon::parse($request->appointment_date)->dayOfWeek;
                $activeDays = $rules['active_days'] ?? [];
                if (!in_array($dayOfWeek, $activeDays)) {
                    throw new \Exception('آزمایشگاه در تاریخ انتخابی فعالیتی ندارد.');
                }

                // ۲) چک شیفت فعال
                $shiftType = (int)$request->shift_type;
                $shiftConfig = $rules['shifts'][$shiftType] ?? null;
                if (!$shiftConfig || empty($shiftConfig['isActive'])) {
                    throw new \Exception('شیفت انتخابی غیرفعال است.');
                }

                // ۳) چک محدودیت زمانی (۱ ساعت مانده به پایان شیفت)
                $appointmentDateOnly = \Carbon\Carbon::parse($request->appointment_date)->toDateString();
                $shiftEnd = \Carbon\Carbon::parse($appointmentDateOnly . ' ' . $shiftConfig['end']);

                if (now()->greaterThanOrEqualTo($shiftEnd->copy()->subHour())) {
                    throw new \Exception('زمان مجاز برای اختصاص این شیفت به پایان رسیده است (حداقل 1 ساعت تا پایان شیفت).');
                }

                // ۴) تولید شماره صف جدید در تاریخ و شیفت جدید (با قفل، اما بدون محدودیت ظرفیت)
                $maxQueueNumber = DB::table('users_labs_requests')
                    ->where('lab_id', $labId)
                    ->where('appointment_date', $request->appointment_date)
                    ->where('shift_type', $request->shift_type)
                    ->lockForUpdate()
                    ->max('daily_queue_number');

                $dailyQueueNumber = ((int)($maxQueueNumber ?? 0)) + 1;

                // افزودن شماره صف جدید به داده‌های آپدیت
                $updateData['daily_queue_number'] = $dailyQueueNumber;
            }

            // ثبت تغییرات در دیتابیس
            DB::table('users_labs_requests')->where('id', $id)->update($updateData);

            DB::commit();
            return $this->success(null, 'زمان‌بندی با موفقیت تغییر کرد.');

        } catch (\Exception $e) {
            DB::rollBack();
            // خطاهایی که ما پرتاب کردیم (از نوع Rule Validation)
            return $this->error($e->getMessage(), 422);
        }
    }


    public function uploadResult(Request $request, $id)
    {
        $request->validate([
            'test_pack_id' => 'required|integer',
            'file' => 'required|file|mimes:jpeg,png,jpg,gif,pdf|max:2048',
            'note' => 'nullable|string',
        ]);

        $file = $request->file('file');
        $testPackId = $request->input('test_pack_id');

        // ذخیره فایل در دیسک local (پوشه storage/app/lab_results) - غیرقابل دسترس از بیرون
        $path = $file->store('lab_results', 'local');

        // بررسی وجود نتیجه از قبل
        $existingResult = DB::table('lab_request_results')
            ->where('lab_request_id', $id)
            ->where('lab_request_test_pack_id', $testPackId)
            ->first();

        if ($existingResult) {
            // حذف فایل قبلی از سرور ایمن برای جلوگیری از اشغال فضا
            if (Storage::disk('local')->exists($existingResult->file_path)) {
                Storage::disk('local')->delete($existingResult->file_path);
            }

            // آپدیت رکورد موجود
            DB::table('lab_request_results')
                ->where('id', $existingResult->id)
                ->update([
                    'file_path' => $path, // فقط مسیر داخلی ذخیره می‌شود
                    'file_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getClientMimeType(),
                    'note' => $request->input('note'),
                    'updated_at' => now(),
                ]);

            $resultId = $existingResult->id;
            $message = 'نتیجه آزمایش با موفقیت بروزرسانی شد';
            $statusCode = 200;

        } else {
            // ایجاد رکورد جدید
            $resultId = DB::table('lab_request_results')->insertGetId([
                'lab_request_id' => $id,
                'lab_request_test_pack_id' => $testPackId,
                'file_path' => $path, // فقط مسیر داخلی ذخیره می‌شود
                'file_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'status' => 1,
                'note' => $request->input('note'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $message = 'نتیجه آزمایش با موفقیت آپلود شد';
            $statusCode = 201;
        }

        DB::table('users_labs_requests')
            ->where('id', $id)
            ->update(['status' => 4]);

        return response()->json([
            'message' => $message,
            'result_id' => $resultId,
            // مسیر فیزیکی را به فرانت نمی‌دهیم، فقط یک شناسه برای تولید لینک می‌دهیم
        ], $statusCode);
    }

    /**
     * دانلود ایمن فایل نتیجه آزمایش
     */
    public function downloadResultFile(Request $request, $resultId)
    {
        $labId = $request->lab_id;

        // پیدا کردن فایل و اطمینان از اینکه متعلق به همین آزمایشگاه است
        $result = DB::table('lab_request_results as lrr')
            ->join('users_labs_requests as ulr', 'lrr.lab_request_id', '=', 'ulr.id')
            ->where('lrr.id', $resultId)
            ->where('ulr.lab_id', $labId) // بررسی سطح دسترسی امنیتی
            ->select('lrr.file_path', 'lrr.file_name', 'lrr.mime_type')
            ->first();

        if (!$result) {
            return response()->json(['status' => false, 'message' => 'فایل یافت نشد یا عدم دسترسی'], 404);
        }

        if (!Storage::disk('local')->exists($result->file_path)) {
            return response()->json(['status' => false, 'message' => 'فایل فیزیکی در سرور یافت نشد'], 404);
        }

        // ارسال فایل به کاربر با هدرهای مناسب
        return Storage::disk('local')->response($result->file_path, $result->file_name);
    }


    /**
     * بروزرسانی وضعیت درخواست
     */
    public function updateStatus(Request $request, int $id)
    {
        $labId = $request->lab_id;

        $exists = DB::table('users_labs_requests')
            ->where('id', $id)
            ->where('lab_id', $labId)
            ->exists();

        if (!$exists) {
            return $this->error('درخواست یافت نشد', 404);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('داده‌های ورودی نامعتبر است', 422, $validator->errors());
        }

        DB::table('users_labs_requests')
            ->where('id', $id)
            ->where('lab_id', $labId)
            ->update(['status' => $request->input('status')]);

        return $this->success(null, 'وضعیت درخواست بروزرسانی شد');
    }

    /**
     * آمار کلی درخواست‌ها
     */
    public function stats(Request $request)
    {
        $labId = $request->lab_id;

        $total = DB::table('users_labs_requests')->where('lab_id', $labId)->count();
        $pending = DB::table('users_labs_requests')->where('lab_id', $labId)->where('status', 0)->count();
        $confirmed = DB::table('users_labs_requests')->where('lab_id', $labId)->where('status', 1)->count();
        $rejected = DB::table('users_labs_requests')->where('lab_id', $labId)->where('status', 2)->count();

        return $this->success([
            'total'     => $total,
            'pending'   => $pending,
            'confirmed' => $confirmed,
            'rejected'  => $rejected,
        ]);
    }
    // متد جدید برای دریافت لیست آزمایش‌های تعریف شده برای این آزمایشگاه (جهت نمایش در دراپ‌داون فرانت)
    public function getAvailableTests(Request $request)
    {
        $labId = $request->lab_id;
        $tests = DB::table('labs_tests as lt')
            ->join('test_packs as tp', 'tp.id', '=', 'lt.test_pack_id')
            ->where('lt.lab_id', $labId)
            ->select('lt.id as lab_test_id', 'tp.name',  DB::raw('lt.price / 10 as price'))
            ->get();

        return $this->success($tests);
    }

    // اصلاح متد ثبت آزمایش برای درخواست
    public function assignTestPacks(Request $request, $id, OrderService $orderService)
    {
        $labId = $request->lab_id;

        $request->validate([
            'lab_test_ids' => 'required|array',
            'lab_test_ids.*' => 'integer|exists:labs_tests,id'
        ]);

        $labTestIds = $request->input('lab_test_ids');

        DB::beginTransaction();
        try {
            // ۱. بررسی وجود درخواست
            $labRequest = DB::table('users_labs_requests')
                ->where('id', $id)
                ->where('lab_id', $labId)
                ->first();

            if (!$labRequest) {
                return $this->error('درخواست یافت نشد.', 404);
            }

            // ۲. محاسبه مجموع هزینه آزمایش‌های انتخاب شده از جدول labs_tests
            $labTests = DB::table('labs_tests')
                ->whereIn('id', $labTestIds)
                ->where('lab_id', $labId)
                ->get();

            $totalPrice = $labTests->sum('price');

            // ۳. حذف تست‌های قبلی این درخواست (در صورت ویرایش مجدد)
            DB::table('lab_request_test_packs')->where('lab_request_id', $id)->delete();

            // ۴. آماده‌سازی دیتا برای ثبت در جدول واسط
            $insertData = [];
            $now = now();
            foreach ($labTests as $test) {
                $insertData[] = [
                    'lab_request_id' => $id,
                    'lab_test_id' => $test->id, // در ساختار شما این فیلد lab_test_id است
                ];
            }

            // ۵. درج در جدول واسط
            if(count($insertData) > 0) {
                DB::table('lab_request_test_packs')->insert($insertData);
            }

            // ۶. آپدیت قیمت کل در جدول درخواست اصلی و تغییر وضعیت به 1 (در انتظار پرداخت)
            DB::table('users_labs_requests')->where('id', $id)->update([
                'total_price' => $totalPrice,
                'status' => 1, // 1: در انتظار پرداخت
                'updated_at' => $now,
            ]);

            // ۷. ایجاد یا ویرایش سفارش (Order) برای بیمار
            // شناسه 5 به معنای پرداخت فاکتور آزمایشگاه است
            $orderService->createOrReuse(
                userId: $labRequest->user_id, // شناسه کاربری که درخواست را داده است (بیمار)
                reasonId: 5,
                reasonRef: $id, // شناسه درخواست آزمایشگاه
                amount: $totalPrice,
                description: "پرداخت فاکتور آزمایشگاه - درخواست #{$id}",
                providerId: $labId,
            );

            DB::commit();

            return $this->success([
                'total_price' => $totalPrice/10
            ], 'آزمایش‌ها با موفقیت ثبت و هزینه جهت پرداخت برای کاربر ارسال شد.');

        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error('خطا در ثبت اطلاعات: ' . $e->getMessage(), 500);
        }
    }
    // متد جدید برای حذف تمام آزمایش‌های تخصیص داده شده به یک درخواست
    public function unassignTestPacks(Request $request, $id)
    {
        $labId = $request->lab_id;

        DB::beginTransaction();
        try {
            // ۱. بررسی وجود درخواست
            $labRequest = DB::table('users_labs_requests')
                ->where('id', $id)
                ->where('lab_id', $labId)
                ->first();

            if (!$labRequest) {
                return $this->error('درخواست یافت نشد.', 404);
            }

            // ۲. حذف تست‌ها از جدول واسط
            DB::table('lab_request_test_packs')
                ->where('lab_request_id', $id)
                ->delete();

            // ۳. صفر کردن قیمت و بازگردانی وضعیت به 0
            DB::table('users_labs_requests')->where('id', $id)->update([
                'total_price' => 0,
                'status' => 0,
                'updated_at' => now(),
            ]);

            // ۴. لغو سفارشی (Order) که قبلاً برای این درخواست ساخته شده بود
            DB::table('orders')
                ->where('user_id', $labRequest->user_id)
                ->where('reason_id', 5)
                ->where('reason_ref', $id)
                ->where('status', 1) // فقط اگر در حالت Pending است
                ->update([
                    'status' => 3, // 3: Cancelled
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);

            DB::commit();

            return $this->success([], 'آزمایش‌های قبلی با موفقیت حذف شدند و می‌توانید مجدداً انتخاب کنید.');

        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error('خطا در حذف اطلاعات: ' . $e->getMessage(), 500);
        }
    }
    public function downloadPatientPrescription(Request $request, $id, $fileName)
    {
        // نکته مهم: شناسه آزمایشگاهِ کاربرِ لاگین‌شده را دریافت می‌کنیم.
        // بسته به ساختار دیتابیس شما، این مقدار ممکن است request()->user()->lab_id یا مشابه آن باشد.
        $labId = $request->user()->lab_id;

        // ۱. بررسی سطح دسترسی:
        // آیا این نسخه به این آزمایشگاه اختصاص یافته؟ یا هنوز هیچ آزمایشگاهی آن را برنداشته (null)؟
        $hasAccess = DB::table('users_labs_requests')
            ->where('user_prescription_id', $id)
            ->where(function ($query) use ($labId) {
                $query->where('lab_id', $labId)
                    ->orWhereNull('lab_id'); // اجازه دسترسی در صورتی که هنوز کسی درخواست را نپذیرفته
            })
            // ->where('status', 'pending') // در صورت نیاز می‌توانید وضعیت درخواست را هم چک کنید تا فقط درخواست‌های فعال باز شوند
            ->exists();

        if (!$hasAccess) {
            return response()->json(['success' => false, 'message' => 'شما دسترسی به این نسخه را ندارید.'], 403);
        }

        // ۲. دریافت اطلاعات نسخه برای بررسی فایل‌ها
        $prescription = DB::table('users_prescriptions')->where('id', $id)->first();

        if (!$prescription) {
            return response()->json(['success' => false, 'message' => 'نسخه یافت نشد.'], 404);
        }

        // ۳. اطمینان از اینکه فایلی که درخواست شده، دقیقاً در دیتابیس ثبت شده است
        $details = json_decode($prescription->details, true);
        $files = $details['files'] ?? [];

        // استخراج نام خالص فایل برای جلوگیری از تکرار پوشه (مثل prescriptions/prescriptions)
        // همچنین جلوگیری از حملات Directory Traversal (مثل ../../)
        $pureFileName = basename($fileName);
        $targetPath = 'prescriptions/' . $pureFileName;

        if (!in_array($targetPath, $files)) {
            // برای دیباگ موقت می‌توانید این مقادیر را بررسی کنید تا ببینید دقیقاً چه چیزی مقایسه می‌شود
            // پس از رفع مشکل، مقادیر debug را پاک کنید
            return response()->json([
                'success' => false,
                'message' => 'فایل غیرمجاز است یا یافت نشد.',
                'debug_info' => [
                    'received_from_url' => $fileName,
                    'calculated_target_path' => $targetPath,
                    'files_in_database' => $files
                ]
            ], 404);
        }

        // ۴. بررسی وجود فایل در سرور
        if (!Storage::disk('local')->exists($targetPath)) {
            return response()->json(['success' => false, 'message' => 'فایل نسخه در سرور موجود نیست.'], 404);
        }

        // ۵. ارسال امن فایل به سمت فرانت‌اند (آزمایشگاه)
        $mimeType = Storage::disk('local')->mimeType($targetPath);

        // نکته مهم: در اینجا به جای $fileName باید از $pureFileName استفاده کنید
        // تا مرورگر و لاراول به وجود اسلش در نام فایل ایراد نگیرند.
        return Storage::disk('local')->response($targetPath, $pureFileName, [
            'Content-Type' => $mimeType,
        ]);

    }
    /**
     * دریافت لیست کارمندان همین آزمایشگاه برای دراپ‌داون ارجاع
     */
    public function getStaffList(Request $request)
    {
        $labId = $request->lab_id;

        $staffs = DB::table('medical_centers_staffs as mcs')
            ->join('users as u', 'u.id', '=', 'mcs.staff_id')
            ->where('mcs.center_id', $labId)
            ->where('mcs.center_type', 'lab')
            ->where('mcs.is_active', 1)
            ->select('u.id as staff_id', 'u.name', 'u.phone')
            ->get();

        return $this->success($staffs);
    }

    /**
     * ارجاع درخواست به یک کارمند خاص توسط ادمین
     */
    public function assignToStaff(Request $request, $id)
    {
        $labId = $request->lab_id;

        $request->validate([
            'staff_id' => 'required|integer'
        ]);

        // بررسی اینکه کارمند متعلق به همین آزمایشگاه باشد
        $isValidStaff = DB::table('medical_centers_staffs')
            ->where('center_id', $labId)
            ->where('staff_id', $request->staff_id)
            ->where('center_type', 'lab')
            ->where('is_active', 1)
            ->exists();

        if (!$isValidStaff) {
            return $this->error('کارمند انتخاب شده معتبر نیست یا در این آزمایشگاه فعال نمی‌باشد.', 422);
        }

        $labRequest = DB::table('users_labs_requests')
            ->where('id', $id)
            ->where('lab_id', $labId)
            ->first();

        if (!$labRequest) {
            return $this->error('درخواست یافت نشد.', 404);
        }

        // بررسی اینکه پرداخت انجام شده باشد (مثلا وضعیت بالاتر از 1 باشد)
        if ($labRequest->status < 2) {
            return $this->error('ابتدا باید هزینه درخواست توسط بیمار پرداخت شود.', 403);
        }

        DB::table('users_labs_requests')->where('id', $id)->update([
            'staff_id' => $request->staff_id,
            'updated_at' => now(),
        ]);

        return $this->success(null, 'درخواست با موفقیت به کارمند ارجاع داده شد.');
    }



}
