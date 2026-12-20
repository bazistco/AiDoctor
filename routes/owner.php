<?php

use App\Http\Controllers\Api\Owner\Beauty\BeautyClinicRequestController;
use App\Http\Controllers\Api\Owner\Beauty\BeautyClinicScheduleController;
use App\Http\Controllers\Api\Owner\Beauty\BeautyClinicServiceController;
use App\Http\Controllers\Api\Owner\Beauty\BeautyDashboardController;
use App\Http\Controllers\Api\Owner\Beauty\BeautyProfileController;
use App\Http\Controllers\Api\Owner\Lab\LabRulesController;
use App\Http\Controllers\Api\Owner\Labs\LabAuthController;
use App\Http\Controllers\Api\Owner\Labs\LabProfileController;
use App\Http\Controllers\Api\Owner\Labs\LabRequestController;
use App\Http\Controllers\Api\Owner\Labs\LabStaffController;
use App\Http\Controllers\Api\Owner\Labs\LabTestController;
use App\Http\Controllers\Api\Owner\MedicalCenters\CoverageController;
use App\Http\Controllers\Api\Owner\MedicalCenters\MedicalCenterProfileController;
use App\Http\Controllers\Api\Owner\MedicalCenters\MedicalCenterRequestController;
use App\Http\Controllers\Api\Owner\MedicalCenters\MedicalCenterServiceController;
use App\Http\Controllers\Api\Owner\MedicalCenters\MedicalCenterStaffController;
use App\Http\Controllers\Api\Owner\Pharmacies\PharmacyAuthController;
use App\Http\Controllers\Api\Owner\Pharmacies\PharmacyRequestController;
use App\Http\Controllers\Api\Owner\Pharmacies\PharmacyProfileController;
use App\Http\Controllers\Api\Owner\Pharmacies\PharmacyStaffController;
use App\Http\Controllers\Owner\Labs\LabDashboardController;
use Illuminate\Support\Facades\Route;


Route::prefix('beauty-clinic')->group(function () {
    // عمومی (بدون توکن)
    Route::middleware('is_service_active:beauty_clinic')->post('/login', [\App\Http\Controllers\Api\Owner\Beauty\BeautyAuthController::class, 'login']);
    Route::post('/verify', [\App\Http\Controllers\Api\Owner\Beauty\BeautyAuthController::class, 'verify']);

    Route::middleware(['auth:sanctum', 'user.active', 'role:beauty_clinic','ownership:beauty_clinic'])->group(function () {

        Route::prefix('documents')->group(function () {
            Route::get('/status', [BeautyProfileController::class, 'getDocumentsStatus']);
            Route::post('/send-manager-otp', [BeautyProfileController::class, 'sendManagerOtp']);
            Route::post('/verify-manager-otp', [BeautyProfileController::class, 'verifyManagerOtpAndShahkar']);
            Route::post('/upload', [BeautyProfileController::class, 'uploadDocuments']);
            Route::match(['get', 'options'], '/download/{type?}', [BeautyProfileController::class, 'downloadDocument']);
        });

        Route::post('/pay-subscription-fee', [BeautyProfileController::class, 'paySubscriptionFee']);
        Route::put('/status', [BeautyDashboardController::class, 'toggleStatus']);
        Route::get('/dashboard', [BeautyDashboardController::class, 'index']);
        Route::prefix('schedule')->group(function () {
            Route::get('/rules', [BeautyClinicScheduleController::class, 'getRules']);
            Route::post('/rules', [BeautyClinicScheduleController::class, 'saveRules']);
            Route::post('/generate-slots-batch', [BeautyClinicScheduleController::class, 'generateSlotsBatch']);
            Route::get('/calendar-summary', [BeautyClinicScheduleController::class, 'calendarSummary']);
            Route::get('/slots', [BeautyClinicScheduleController::class, 'getSlotsByDate']);
            Route::patch('/slots/{id}/toggle-status', [BeautyClinicScheduleController::class, 'toggleSlotStatus']);
        });
        Route::get('/profile', [\App\Http\Controllers\Api\Owner\Beauty\BeautyProfileController::class, 'show']);
        Route::get('/requests', [BeautyClinicRequestController::class, 'index']);
        Route::get('/requests/{id}', [BeautyClinicRequestController::class, 'show']);
        Route::get('/finance', [\App\Http\Controllers\Api\Owner\Beauty\BeautyProfileController::class, 'finance']);
        Route::match(['put', 'post'], '/profile', [\App\Http\Controllers\Api\Owner\Beauty\BeautyProfileController::class, 'update']);        // عملیات روی درخواست
        Route::post('/requests/{id}/accept', [BeautyClinicRequestController::class, 'accept']);
        Route::put('/requests/{id}/schedule', [BeautyClinicRequestController::class, 'updateSchedule']);
        Route::put('/requests/{id}/status', [BeautyClinicRequestController::class, 'updateStatus']);

        // مدیریت خدمات درخواست
        Route::get('/services/available', [BeautyClinicRequestController::class, 'availableServices']);
        Route::post('/requests/{id}/assign-services', [BeautyClinicRequestController::class, 'assignServices']);
        Route::delete('/requests/{id}/assign-services', [BeautyClinicRequestController::class, 'unassignServices']);

        // دانلود امن فایل ضمیمه مشاوره
        Route::get('/prescription-file/{prescriptionId}/{fileName}', [BeautyClinicRequestController::class, 'downloadFile']);

        Route::get('/services', [BeautyClinicServiceController::class, 'index']);
        Route::get('/service-packs', [BeautyClinicServiceController::class, 'availablePacks']);
        Route::post('/services', [BeautyClinicServiceController::class, 'store']);
        Route::post('/services/{id}', [BeautyClinicServiceController::class, 'update']); // POST برای پشتیبانی از آپلود عکس
        Route::put('/services/{id}/toggle', [BeautyClinicServiceController::class, 'toggleStatus']);
    });

});
Route::prefix('pharmacy')->name('pharmacy.')->group(function () {

    // 1. احراز هویت (بدون نیاز به توکن)
    Route::middleware('is_service_active:pharmacy')->post('/login', [PharmacyAuthController::class, 'login'])->middleware('throttle:5,1')->name('login');
    Route::post('/verify', [PharmacyAuthController::class, 'verify'])->middleware('throttle:5,1')->name('verify');

    // 2. روت‌های نیازمند احراز هویت و دسترسی داروخانه
    Route::middleware(['auth:sanctum', 'user.active', 'role:pharmacy', 'ownership:pharmacy'])->group(function () {
        // مدارک و احراز هویت مدیر داروخانه
        Route::prefix('documents')->group(function () {
            Route::get('/status', [PharmacyProfileController::class, 'getDocumentsStatus']);
            Route::post('/send-manager-otp', [PharmacyProfileController::class, 'sendManagerOtp']);
            Route::post('/verify-manager-otp', [PharmacyProfileController::class, 'verifyManagerOtpAndShahkar']);
            Route::post('/upload', [PharmacyProfileController::class, 'uploadDocuments']);
            Route::match(['get', 'options'], '/download/{type?}', [PharmacyProfileController::class, 'downloadDocument']);
        });

// پرداخت حق اشتراک سالانه داروخانه
        Route::post('/pay-subscription-fee', [PharmacyProfileController::class, 'paySubscriptionFee']);

        Route::get('/finance', [PharmacyProfileController::class, 'finance']);
        Route::get('/dashboard', [PharmacyProfileController::class, 'dashboard']);
        Route::post('/toggle-status', [PharmacyProfileController::class, 'toggleStatus']);
        Route::get('/profile', [PharmacyProfileController::class, 'show']);
        Route::post('/profile/update', [PharmacyProfileController::class, 'update']);
        Route::get('/medicines/search', [PharmacyRequestController::class, 'searchMedicines']);

        Route::get('/staffs', [PharmacyStaffController::class, 'index']);
        Route::post('/staffs', [PharmacyStaffController::class, 'store']);
        Route::put('/staffs/{id}', [PharmacyStaffController::class, 'update']);
        Route::patch('/staffs/{id}/toggle-status', [PharmacyStaffController::class, 'toggleStatus']);
        Route::delete('/staffs/{id}', [PharmacyStaffController::class, 'destroy']);
        Route::prefix('requests')->name('requests.')->group(function () {
            // لیست درخواست‌ها (خام و پذیرفته شده)
            Route::get('/', [PharmacyRequestController::class, 'index'])->name('index');

            // آمار داشبورد
            Route::get('/stats', [PharmacyRequestController::class, 'stats'])->name('stats');

            // جزئیات یک درخواست خاص
            Route::get('/{id}', [PharmacyRequestController::class, 'show'])->name('show');

            // تغییر وضعیت درخواست (تکمیل و ...)
            Route::patch('/{id}/status', [PharmacyRequestController::class, 'updateStatus'])->name('updateStatus');

            // مدیریت اقلام یک درخواست
            Route::post('/{id}/items', [PharmacyRequestController::class, 'addItem']);
            Route::delete('/{id}/items/{itemId}', [PharmacyRequestController::class, 'removeItem']);

            // پذیرش و آزادسازی درخواست‌های خام
            Route::post('/{id}/accept', [PharmacyRequestController::class, 'acceptRequest'])->name('accept');
            Route::post('/{id}/release', [PharmacyRequestController::class, 'releaseRequest'])->name('release');
            Route::patch('/{id}/mark-preparing', [PharmacyRequestController::class, 'markAsPreparing']);
            Route::patch('/{id}/mark-ready', [PharmacyRequestController::class, 'markAsReadyForDelivery']);
            Route::patch('/{id}/mark-delivering', [PharmacyRequestController::class, 'markAsDelivering']);
            Route::patch('/{id}/mark-delivered', [PharmacyRequestController::class, 'markAsDelivered']);
            Route::patch('/{id}/mark-completed', [PharmacyRequestController::class, 'markAsCompleted']);
            Route::patch('/{id}/cancel', [PharmacyRequestController::class, 'cancelRequest']);
            Route::get('/{id}/prescription/{fileName}', [PharmacyRequestController::class, 'downloadPharmacyPrescription'])->where('fileName', '.*');
        });

    });
});
// Lab Owner Routes
Route::prefix('lab')->name('lab.')->group(function () {
    // Authentication
    Route::middleware('is_service_active:lab')->post('/login', [LabAuthController::class, 'login'])->middleware('throttle:5,1')->name('login');
    Route::post('/verify', [LabAuthController::class, 'verify'])->middleware('throttle:5,1')->name('verify');

    Route::middleware(['auth:sanctum', 'user.active', 'role:lab', 'ownership:lab'])->group(function () {

        Route::get('/dashboard', [LabDashboardController::class, 'index']);
      // Documents
        Route::prefix('documents')->name('documents.')->group(function () {
            Route::get('/status', [LabProfileController::class, 'getDocumentsStatus'])->name('status');
            Route::post('/send-manager-otp', [LabProfileController::class, 'sendManagerOtp'])->name('send-otp');
            Route::post('/verify-manager-otp', [LabProfileController::class, 'verifyManagerOtpAndShahkar'])->name('verify-otp');
            Route::post('/upload', [LabProfileController::class, 'uploadDocuments'])->name('upload');
            Route::match(['get', 'options'], '/download/{type?}', [LabProfileController::class, 'downloadDocument'])->name('download');
        });

        // Subscription
        Route::post('/pay-subscription-fee', [LabProfileController::class, 'paySubscriptionFee'])->name('subscription.pay');

        // Profile
        Route::get('/finance', [LabProfileController::class, 'finance'])->name('profile.finance');
        Route::get('/profile', [LabProfileController::class, 'show'])->name('profile.show');
        Route::put('/profile', [LabProfileController::class, 'update'])->name('profile.update');
        Route::put('/status', [LabProfileController::class, 'toggleStatus'])->name('profile.status');
        Route::get('/rules/get', [LabRulesController::class, 'getRules']);
        Route::post('/rules/save', [LabRulesController::class, 'saveRules']);
        Route::get('/rules/regions', [LabRulesController::class, 'getRegions']);

        Route::get('/tests/available', [LabRequestController::class, 'getAvailableTests']);
        Route::get('/test-packs', [LabTestController::class, 'getTestPacks'])->name('test-packs.index');
        Route::get('/tests', [LabTestController::class, 'index'])->name('tests.index');
        Route::post('/tests', [LabTestController::class, 'store'])->name('tests.store');
        Route::get('/tests/{id}', [LabTestController::class, 'show'])->name('tests.show');
        Route::put('/tests/{id}', [LabTestController::class, 'update'])->name('tests.update');
        Route::delete('/tests/{id}', [LabTestController::class, 'destroy'])->name('tests.destroy');
        // Requests
        Route::get('staff-list', [LabRequestController::class, 'getStaffList']);
        Route::post('lab-requests/{id}/assign', [LabRequestController::class, 'assignToStaff']);
        Route::post('requests/{id}/accept', [LabRequestController::class, 'acceptRequest']);
        Route::put('requests/{id}/schedule', [LabRequestController::class, 'updateSchedule']);
        Route::delete('/requests/{id}/assign-tests', [LabRequestController::class, 'unassignTestPacks']);
        Route::post('/requests/{id}/assign-tests', [LabRequestController::class, 'assignTestPacks']);
        Route::get('results', [LabRequestController::class, 'getResults']);
        Route::post('/requests/{id}/results', [LabRequestController::class, 'uploadResult']);
        Route::get('/lab-requests/results/{result_id}/download', [LabRequestController::class, 'downloadResultFile'])->name('results.download')->where('fileName', '.*');
        Route::get('/prescription-file/{id}/{fileName}', [LabRequestController::class, 'downloadPatientPrescription'])->name('prescription.download')->where('fileName', '.*'); ;
        Route::get('/schedule', [LabRequestController::class, 'schedule']);
        Route::get('/requests', [LabRequestController::class, 'index'])->name('requests.index');
        Route::get('/requests/stats', [LabRequestController::class, 'stats'])->name('requests.stats');
        Route::get('/requests/{id}', [LabRequestController::class, 'show'])->name('requests.show');
        Route::put('/requests/{id}/status', [LabRequestController::class, 'updateStatus'])->name('requests.updateStatus');

        Route::get('/staffs', [LabStaffController::class, 'index']);
        Route::post('/staffs', [LabStaffController::class, 'store']);
        Route::put('/staffs/{id}', [LabStaffController::class, 'update']);
        Route::patch('/staffs/{id}/toggle-status', [LabStaffController::class, 'toggleStatus']);
        Route::delete('/staffs/{id}', [LabStaffController::class, 'destroy']);
    });
});
// Medical Center Owner Routes
Route::prefix('medical-center')->name('medical_center.')->group(function () {

    Route::middleware('is_service_active:medical-center')->post('/login', [\App\Http\Controllers\Api\Owner\MedicalCenters\MedicalCenterAuthController::class, 'login'])->middleware('throttle:5,1')->name('login');
    Route::post('/verify', [\App\Http\Controllers\Api\Owner\MedicalCenters\MedicalCenterAuthController::class, 'verify'])->middleware('throttle:5,1')->name('verify');

    Route::middleware(['auth:sanctum', 'user.active', 'role:medical_center','ownership:medical_center'])->group(function () {

        // مدارک و احراز هویت مدیر مرکز درمانی
        Route::prefix('documents')->group(function () {
            Route::get('/status', [MedicalCenterProfileController::class, 'getDocumentsStatus']);
            Route::post('/send-manager-otp', [MedicalCenterProfileController::class, 'sendManagerOtp']);
            Route::post('/verify-manager-otp', [MedicalCenterProfileController::class, 'verifyManagerOtpAndShahkar']);
            Route::post('/upload', [MedicalCenterProfileController::class, 'uploadDocuments']);
            Route::match(['get', 'options'], '/download/{type?}', [MedicalCenterProfileController::class, 'downloadDocument']);
        });

// پرداخت حق اشتراک مرکز درمانی (reason_id = 14)
        Route::post('/pay-subscription-fee', [MedicalCenterProfileController::class, 'paySubscriptionFee']);

        Route::get('/dashboard', [MedicalCenterProfileController::class, 'dashboard']);
        Route::post('/toggle-status', [MedicalCenterProfileController::class, 'toggleStatus']);
        Route::get('/finance', [MedicalCenterProfileController::class, 'finance'])->name('profile.finance');
        Route::get('/profile', [MedicalCenterProfileController::class, 'show'])->name('profile.show');
        Route::put('/profile', [MedicalCenterProfileController::class, 'update'])->name('profile.update');

        Route::get('/coverage/regions', [CoverageController::class, 'getAvailableRegions']);
        Route::get('/coverage/rules', [CoverageController::class, 'getRules']);
        Route::post('/coverage/rules', [CoverageController::class, 'saveRules']);

        // Staff
        Route::get('/staff', [MedicalCenterStaffController::class, 'index'])->name('staff.index');
        Route::post('/staff', [MedicalCenterStaffController::class, 'store'])->name('staff.store');
        Route::get('/staff/{id}', [MedicalCenterStaffController::class, 'show'])->name('staff.show');
        Route::put('/staff/{id}', [MedicalCenterStaffController::class, 'update'])->name('staff.update');
        Route::delete('/staff/{id}', [MedicalCenterStaffController::class, 'destroy'])->name('staff.destroy');

        // Services
        Route::get('/services/list', [MedicalCenterServiceController::class, 'getAvailableServices']);
        Route::get('/services', [MedicalCenterServiceController::class, 'index'])->name('services.index');
        Route::post('/services', [MedicalCenterServiceController::class, 'store'])->name('services.store');
        Route::get('/services/{id}', [MedicalCenterServiceController::class, 'show'])->name('services.show');
        Route::put('/services/{id}', [MedicalCenterServiceController::class, 'update'])->name('services.update');
        Route::delete('/services/{id}', [MedicalCenterServiceController::class, 'destroy'])->name('services.destroy');
        Route::patch('services/{id}/toggle', [MedicalCenterServiceController::class, 'toggle']);

        // Requests
        Route::get('/requests', [MedicalCenterRequestController::class, 'index'])->name('requests.index');
        Route::get('/requests/stats', [MedicalCenterRequestController::class, 'stats'])->name('requests.stats');
        Route::get('/requests/{id}', [MedicalCenterRequestController::class, 'show'])->name('requests.show');
        Route::put('/requests/{id}/status', [MedicalCenterRequestController::class, 'updateStatus'])->name('requests.updateStatus');
        Route::post('/requests/{id}/assign', [MedicalCenterRequestController::class, 'assignStaff'])->name('requests.assignStaff');
        Route::post('/requests/{id}/report', [MedicalCenterRequestController::class, 'submitReport'])->name('requests.submitReport');

        // برنامه‌ریزی
        Route::get('/schedule', [MedicalCenterRequestController::class, 'schedule']);

        // درخواست‌های پرسنل
        Route::get('/staff/{staffId}/requests', [MedicalCenterRequestController::class, 'staffAssignedRequests']);


    });
    // Profile

});
