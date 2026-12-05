<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicRequestController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// الصفحة الرئيسية العامّة: تعريف بالمحاكاة ونموذج طلب الانضمام. لم تعد تحوّل
// إلى اللوحة — المشرف يدخلها عبر /login أو /dashboard مباشرةً.
Route::get('/', fn () => Inertia::render('Home'))->name('home');

// إرسال طلب الانضمام — عام بلا مصادقة، لذا throttle صارم لكل IP يحدّ القصف.
// بقية الحماية (honeypot، عدم التعداد، منع التكرار) داخل المتحكّم. تحت api/*
// كي يصيّر معالج الأخطاء أخطاء التحقّق JSON (shouldRenderJsonWhen في
// bootstrap/app.php) بدل إعادة توجيه Inertia.
Route::post('/api/request-access', [PublicRequestController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('request-access');

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'admin'])->name('dashboard');

// صفحة مستقلة لا تبويب داخل Dashboard.vue: محرر المهمة وحده خمسة عشر حقلاً
// وثلاث كتل تفريع، وضمّه إلى ملفٍ من 700 سطر يُخرجه عن حد المراجعة.
Route::get('/simulations', function () {
    return Inertia::render('Simulations');
})->middleware(['auth', 'admin'])->name('simulations');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

// Developer-only control panel — separate credentials (DEV_EMAIL / DEV_PASSWORD_HASH in .env)
//
// Not registered at all unless DEV_PANEL_ENABLED is true, so in a default
// production deployment every /dev/* path is a real 404. A 403 would confirm the
// panel exists; not registering the routes means there is nothing to confirm.
//
// DEV_PANEL_ALLOWLIST narrows it further, and is evaluated before the sign-in
// form is disclosed.
if (config('services.dev.panel_enabled')) {
    Route::prefix('dev')->middleware(\App\Http\Middleware\DevPanelAllowlist::class)->group(function () {
        Route::get('/login', [\App\Http\Controllers\DevController::class, 'showLogin'])->name('dev.login');
        Route::post('/login', [\App\Http\Controllers\DevController::class, 'login'])->middleware('throttle:10,1');

        Route::middleware(\App\Http\Middleware\DevAuth::class)->group(function () {
            Route::get('/', [\App\Http\Controllers\DevController::class, 'panel'])->name('dev.panel');
            Route::post('/logout', [\App\Http\Controllers\DevController::class, 'logout']);
            Route::get('/api/overview', [\App\Http\Controllers\DevController::class, 'overview']);
            Route::get('/api/env', [\App\Http\Controllers\DevController::class, 'envShow']);
            Route::put('/api/env', [\App\Http\Controllers\DevController::class, 'envUpdate']);
            Route::post('/api/deploy', [\App\Http\Controllers\DevController::class, 'deployNow']);
            Route::post('/api/clear-cache', [\App\Http\Controllers\DevController::class, 'clearCache']);
            Route::post('/api/restart-agent', [\App\Http\Controllers\DevController::class, 'restartAgent']);
            Route::get('/api/logs', [\App\Http\Controllers\DevController::class, 'logs']);
        });
    });
}

use App\Http\Controllers\AdminController;
use App\Http\Controllers\MailboxController;
use App\Http\Controllers\SimulationController;

Route::middleware(['auth', 'admin'])->prefix('api/admin')->group(function () {
    Route::get('/status', [AdminController::class, 'status']);
    Route::get('/settings', [AdminController::class, 'settings']);
    Route::put('/settings', [AdminController::class, 'updateSettings']);
    Route::get('/email-chrome', [AdminController::class, 'emailChrome']);
    Route::put('/email-chrome', [AdminController::class, 'updateEmailChrome']);
    Route::get('/trainees', [AdminController::class, 'trainees']);
    Route::post('/trainees', [AdminController::class, 'storeTrainee']);
    Route::delete('/trainees/{trainee}', [AdminController::class, 'destroyTrainee']);

    // طلبات الانضمام: عرض واعتماد ورفض.
    Route::get('/requests', [AdminController::class, 'requests']);
    Route::post('/requests/{traineeRequest}/approve', [AdminController::class, 'approveRequest']);
    Route::post('/requests/{traineeRequest}/reject', [AdminController::class, 'rejectRequest']);
    // الحذف غير الرفض: الرفض قرار يُسجَّل، والحذف إزالة للصف من السجل.
    Route::delete('/requests/{traineeRequest}', [AdminController::class, 'destroyRequest']);
    Route::delete('/requests', [AdminController::class, 'clearReviewedRequests']);
    Route::get('/trainees/{trainee}/attempts', [AdminController::class, 'traineeAttempts']);
    // تأليف المحاكاة. حلّت محل مسارات mission-emails: محرر واحد للمحتوى بدل
    // محرّرَين يفعلان الشيء نفسه على نصفَي النظام.
    Route::get('/simulations', [SimulationController::class, 'index']);
    Route::post('/simulations', [SimulationController::class, 'store']);
    Route::get('/simulations/{sim}', [SimulationController::class, 'show']);
    Route::put('/simulations/{sim}', [SimulationController::class, 'update']);
    Route::delete('/simulations/{sim}', [SimulationController::class, 'destroy']);
    Route::post('/simulations/{sim}/duplicate', [SimulationController::class, 'duplicate']);
    Route::post('/simulations/{sim}/publish', [SimulationController::class, 'publish']);
    Route::post('/simulations/{sim}/unpublish', [SimulationController::class, 'unpublish']);

    // صناديق البريد: نقلٌ تملكه Laravel وحدها، فلا يعبر منها إلى الـ Agent
    // شيء غير العنوان. الاعتمادات لا تخرج في أي رد.
    Route::get('/mailboxes', [MailboxController::class, 'index']);
    Route::post('/mailboxes', [MailboxController::class, 'store']);
    Route::post('/mailboxes/test', [MailboxController::class, 'testAddress']);
    Route::put('/mailboxes/{mailbox}', [MailboxController::class, 'update']);
    Route::delete('/mailboxes/{mailbox}', [MailboxController::class, 'destroy']);
    Route::post('/mailboxes/{mailbox}/test', [MailboxController::class, 'test']);

    // القضية الكاملة: تُقرأ ضمن المحاكاة (show) وتُكتب هنا. لا مسار قراءة
    // مستقل لها عمداً — مسارٌ اسمه full-case يغري بواجهةٍ تعرضه، وهي أقصر طريق
    // إلى تسريبها.
    Route::put('/simulations/{sim}/full-case', [SimulationController::class, 'updateFullCase']);

    Route::get('/simulations/{sim}/mailboxes', [SimulationController::class, 'mailboxes']);
    Route::post('/simulations/{sim}/characters', [SimulationController::class, 'storeCharacter']);
    Route::put('/simulations/{sim}/characters/{key}', [SimulationController::class, 'updateCharacter']);
    Route::delete('/simulations/{sim}/characters/{key}', [SimulationController::class, 'destroyCharacter']);

    Route::post('/simulations/{sim}/documents', [SimulationController::class, 'storeDocument']);
    Route::put('/simulations/{sim}/documents/{doc}', [SimulationController::class, 'updateDocument']);
    Route::delete('/simulations/{sim}/documents/{doc}', [SimulationController::class, 'destroyDocument']);

    // ترتيب المهام قبل {mission}: وإلا التقطه المسار الرقمي وصار "order" معرّفاً.
    Route::put('/simulations/{sim}/missions/order', [SimulationController::class, 'reorderMissions']);
    Route::post('/simulations/{sim}/missions', [SimulationController::class, 'storeMission']);
    Route::put('/simulations/{sim}/missions/{mission}', [SimulationController::class, 'updateMission'])->whereNumber('mission');
    Route::delete('/simulations/{sim}/missions/{mission}', [SimulationController::class, 'destroyMission'])->whereNumber('mission');

    Route::get('/outbox', [AdminController::class, 'outbox']);
    Route::post('/inbound', [AdminController::class, 'inbound']);
    Route::post('/dispatch', [AdminController::class, 'dispatchDue']);
    Route::post('/poll-now', [AdminController::class, 'pollNow']);
    Route::post('/outbox/{outboxEmail}/send-now', [AdminController::class, 'sendNow']);
    // الحذف هو أيضاً إلغاءُ إرسالٍ مجدول: لم تكن للمشرف وسيلة لإيقاف رسالة
    // في الطابور إلا تعديل قاعدة البيانات يدوياً.
    Route::delete('/outbox/{outboxEmail}', [AdminController::class, 'destroyOutbox']);
    Route::delete('/outbox', [AdminController::class, 'clearSentOutbox']);
});
