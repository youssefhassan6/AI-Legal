<?php

namespace App\Http\Controllers;

use App\Models\OutboxEmail;
use App\Models\Setting;
use App\Models\Trainee;
use App\Models\TraineeRequest;
use App\Services\AgentClient;
use App\Services\InboxPoller;
use App\Services\SimulationEngine;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function __construct(
        private SimulationEngine $engine,
        private AgentClient $agent,
    ) {
    }

    public function status()
    {
        // في وضع EWS، الإرسال والاستقصاء يمرّان عبر 443؛ مؤشّرا SMTP/IMAP في
        // اللوحة يعكسان جاهزية القناة الفعّالة لا بروتوكولاً غير مستخدم.
        $ews = \App\Services\Mailboxes::transport() === 'ews';
        $ewsReady = $ews && \App\Services\Mailboxes::pollable() !== [];

        return [
            'agent_up' => $this->agent->isUp(),
            'transport' => \App\Services\Mailboxes::transport(),
            'smtp_configured' => $ews ? $ewsReady : (bool) config('services.mailer_configured'),
            'imap_configured' => $ews ? $ewsReady : InboxPoller::configured(),
        ];
    }

    public function settings()
    {
        return Setting::all_values();
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'reply_delay_minutes' => 'required|integer|min:0|max:10080',
            'next_mission_gap_minutes' => 'required|integer|min:0|max:10080',
            'work_start' => 'required|integer|min:0|max:23',
            'work_end' => 'required|integer|min:1|max:24|gt:work_start',
            'weekend_days' => 'nullable|string|max:20',
            'instant_mode' => 'required|integer|in:0,1',
        ]);

        $data['weekend_days'] = $data['weekend_days'] ?? '';

        return Setting::put($data);
    }

    public function trainees()
    {
        // اسم المحاكاة من الكتالوج لا من صف المتدرب: الاسم قابل للتعديل
        // والمعرّف ليس كذلك. تعذُّر الوصول للـ Agent يعرض المعرّف بدل أن يُفشل
        // الجدول كله.
        $names = [];
        $lengths = [];

        try {
            $catalog = collect($this->agent->simulations());
            $names = $catalog->pluck('name', 'id')->all();
            $lengths = $catalog->pluck('mission_count', 'id')->all();
        } catch (\Throwable $e) {
            // لا شيء: نعرض المعرّف.
        }

        return Trainee::withCount('attempts')
            ->with('attempts:id,trainee_id,mission_id,status,created_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Trainee $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'email' => $t->email,
                'simulation_id' => $t->simulation_id,
                'simulation_name' => $names[$t->simulation_id] ?? $t->simulation_id,
                // شريط التقدم كان مقسوماً على 8 ثابتة؛ محاكاة من ثلاث مهام كانت
                // ستُظهر متدرباً أكملها عند 37%.
                'mission_count' => (int) ($lengths[$t->simulation_id] ?? 0),
                'current_mission' => $t->current_mission,
                'completed' => $t->completed,
                'attempts_count' => $t->attempts_count,
                'passed_count' => $t->attempts
                    ->where('status', '!=', 'poor')
                    ->unique('mission_id')
                    ->count(),
                'last_attempt_at' => $t->attempts->max('created_at'),
            ]);
    }

    public function storeTrainee(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|min:2|max:120',
            'email' => 'required|email|unique:trainees,email',
            'simulation_id' => 'nullable|string|max:60',
        ], [
            'email.unique' => 'هذا البريد الإلكتروني مسجل بالفعل.',
        ]);

        if (! $this->agent->isUp()) {
            throw ValidationException::withMessages([
                'email' => 'خدمة الـ Agent غير متاحة — شغّلها أولاً.',
            ]);
        }

        return response()->json(
            $this->engine->registerTrainee(
                $data['email'],
                $data['name'],
                $this->assignableSimulation($data['simulation_id'] ?? null),
            ),
            201,
        );
    }

    /**
     * المحاكاة التي سيجريها المتدرب: موجودة ومنشورة.
     *
     * مسودة قابلة للإسناد تعني متدرباً يتلقى بريداً بلا موضوع أو يُقيَّم بلا
     * معايير — ولهذا وُجدت حالة "منشورة" أصلاً. الافتراضي القضية المدمجة، فطلبٌ
     * قديم بلا الحقل يظل يعمل.
     */
    private function assignableSimulation(?string $simulationId): string
    {
        $simulationId = $simulationId ?: SimulationEngine::DEFAULT_SIMULATION;

        $match = collect($this->agent->simulations())
            ->firstWhere('id', $simulationId);

        if (! $match) {
            throw ValidationException::withMessages([
                'simulation_id' => 'المحاكاة المختارة غير موجودة.',
            ]);
        }

        if (($match['state'] ?? '') !== 'published') {
            throw ValidationException::withMessages([
                'simulation_id' => 'لا يمكن إسناد متدرب إلى محاكاة غير منشورة.',
            ]);
        }

        return $simulationId;
    }

    public function destroyTrainee(Trainee $trainee)
    {
        $trainee->delete();

        return ['deleted' => $trainee->id];
    }

    /**
     * طلبات الانضمام: المعلّقة أولاً، ثم المُراجَعة، بترتيب زمني. IP يُعرض
     * للمشرف فقط (تدقيق)، ولا يخرج أبداً من المسارات المحميّة.
     */
    public function requests()
    {
        return TraineeRequest::orderByRaw("status = 'pending' DESC")
            ->orderByDesc('created_at')
            ->limit(200)
            ->get(['id', 'email', 'status', 'ip_address', 'reviewed_at', 'created_at']);
    }

    /**
     * اعتماد طلب: ينشئ المتدرب ويطلق بريد المهمة الأولى — نفس مسار التسجيل
     * اليدوي بالضبط (registerTrainee)، فلا يوجد طريقان لدخول متدرب للنظام.
     *
     * إن كان البريد متدرباً فعلاً (طلب مكرّر اعتُمد سابقاً) نكتفي بوسم الطلب
     * معتمَداً بدل محاولة تسجيل مكرّر يفشل على قيد الوحدة.
     */
    public function approveRequest(Request $request, TraineeRequest $traineeRequest)
    {
        if ($traineeRequest->status === TraineeRequest::APPROVED) {
            return response()->json(['status' => 'approved', 'already' => true]);
        }

        if (! $this->agent->isUp()) {
            throw ValidationException::withMessages([
                'request' => 'خدمة الـ Agent غير متاحة — شغّلها أولاً.',
            ]);
        }

        $existing = Trainee::where('email', $traineeRequest->email)->first();

        if (! $existing) {
            // لا اسم في الطلب — النموذج يطلب البريد فقط؛ نشتق الاسم من الجزء
            // المحلي من البريد لأن trainees.name إلزامي.
            $name = ucfirst(explode('@', $traineeRequest->email)[0]);
            $this->engine->registerTrainee(
                $traineeRequest->email,
                $name,
                $this->assignableSimulation($request->input('simulation_id')),
            );
        }

        $traineeRequest->update([
            'status' => TraineeRequest::APPROVED,
            'reviewed_at' => now(),
        ]);

        return response()->json(['status' => 'approved']);
    }

    public function rejectRequest(TraineeRequest $traineeRequest)
    {
        // الرفض صامت عمداً: لا بريد للمرفوض — يمنع الإزعاج وكشف الحالة.
        $traineeRequest->update([
            'status' => TraineeRequest::REJECTED,
            'reviewed_at' => now(),
        ]);

        return response()->json(['status' => 'rejected']);
    }

    /**
     * حذف طلب انضمام من السجل.
     *
     * الحذف ليس رفضاً بصيغة أخرى: الرفض قرارٌ يُسجَّل ويبقى ظاهراً في اللوحة
     * بتاريخه، والحذف إزالةٌ للصف كأنه لم يكن — لطلبات التجربة والمكرّرات
     * وما يملؤه الآليّون. كلاهما مطلوب، ولذلك لم يُستبدل أحدهما بالآخر.
     *
     * أثرٌ يستحق الانتباه: حذف طلب *معلّق* يعيد صاحبه إلى نقطة البداية، إذ
     * منع التكرار في PublicRequestController مبنيّ على وجود طلب معلّق — فيصير
     * بوسعه إرسال طلب جديد فوراً. وهذا هو المقصود من "أزل الطلب" عادةً.
     *
     * والحذف لا يمسّ المتدرب: طلبٌ اعتُمد أنشأ صفاً في trainees مستقلاً عنه،
     * وإزالة الطلب تنظيفُ سجلٍّ لا إلغاءُ تسجيل. حذف المتدرب له مساره.
     */
    public function destroyRequest(TraineeRequest $traineeRequest)
    {
        $traineeRequest->delete();

        return ['deleted' => $traineeRequest->id];
    }

    /**
     * تنظيف السجل: يحذف المُراجَع (معتمَد أو مرفوض) ولا يمسّ المعلّق أبداً.
     *
     * الشرط في الاستعلام لا في الواجهة، كما في تنظيف البريد: زرٌّ في المتصفح
     * يمكن أن يُستدعى مساره مباشرةً، و"تنظيفٌ" يبتلع طلباً لم يُراجَع بعد يُسقط
     * متقدّماً ينتظر رداً بلا أن يعلم أحد.
     */
    public function clearReviewedRequests()
    {
        return ['deleted' => TraineeRequest::where('status', '!=', TraineeRequest::PENDING)->delete()];
    }

    public function traineeAttempts(Trainee $trainee)
    {
        return [
            'trainee' => $trainee,
            'attempts' => $trainee->attempts()->orderBy('created_at')->get(),
        ];
    }

    public function outbox()
    {
        return OutboxEmail::with('trainee:id,name')
            ->orderByRaw('(sent_at IS NOT NULL), send_after DESC')
            ->limit(60)
            ->get()
            ->map(fn (OutboxEmail $o) => [
                'id' => $o->id,
                'kind' => $o->kind,
                'mission_id' => $o->mission_id,
                'from_name' => $o->from_name,
                'subject' => $o->subject,
                'trainee_name' => $o->trainee->name ?? '—',
                'send_after' => $o->send_after?->toIso8601String(),
                'sent_at' => $o->sent_at?->toIso8601String(),
                'delivery' => $o->delivery,
            ]);
    }

    public function inbound(Request $request)
    {
        $data = $request->validate([
            'from_email' => 'required|email',
            'subject' => 'nullable|string|max:300',
            'body' => 'required|string|min:1|max:12000',
        ]);

        $trainee = Trainee::where('email', strtolower($data['from_email']))->first();

        if (! $trainee) {
            return response()->json(['message' => 'لا يوجد متدرب مسجل بهذا البريد.'], 404);
        }

        if ($trainee->completed) {
            return response()->json(['message' => 'هذا المتدرب أكمل المحاكاة بالفعل.'], 400);
        }

        try {
            $result = $this->engine->processIncoming(
                $data['from_email'], $data['subject'] ?? '', $data['body'],
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => 'فشل التقييم — تحقق من خدمة الـ Agent.'], 502);
        }

        return $result;
    }

    public function dispatchDue()
    {
        return ['sent' => $this->engine->dispatchDue()];
    }

    public function pollNow(InboxPoller $poller)
    {
        try {
            $polled = $poller->poll();
            $sent = $this->engine->dispatchDue();
        } catch (\Throwable $e) {
            return response()->json(['message' => 'فشل سحب الوارد — تحقق من إعدادات IMAP.'], 502);
        }

        return ['polled' => $polled, 'sent' => $sent];
    }

    public function sendNow(OutboxEmail $outboxEmail)
    {
        if ($outboxEmail->sent_at) {
            return response()->json(['message' => 'هذه الرسالة أُرسلت بالفعل.'], 400);
        }

        $outboxEmail->update(['send_after' => now()]);
        $this->engine->dispatchDue();

        return ['sent' => true];
    }

    /**
     * حذف رسالة من الطابور — وهو إلغاء الإرسال حين تكون معلّقة.
     *
     * كانت اللوحة تعرض البريد ولا تملك عليه إلا "أرسل الآن": رسالة مجدولة
     * لمتدرب حُذف، أو لقضية أُلغيت، لا سبيل لإيقافها إلا بتحرير قاعدة
     * البيانات على الخادم. والحاجة ليست نظرية — رسالةٌ عالقة ظلّت تعيد
     * المحاولة كل 15 ثانية يومين كاملين ولم يكن للمشرف زر يوقفها.
     *
     * الحذف مسموح على المرسَل أيضاً: الصف حينها سجلٌّ لا فعل، وتنظيفه شأن
     * إداري. أما السباق مع الجدولة — أن يُحذف صفٌّ حجزته دورة الإرسال للتوّ —
     * فغير ضار: `update` على مفتاح غير موجود يمسّ صفراً من الصفوف بلا استثناء،
     * وهو نفس ما يحدث لكل صف يخسر الحجز الذري.
     */
    public function destroyOutbox(OutboxEmail $outboxEmail)
    {
        $outboxEmail->delete();

        return ['deleted' => $outboxEmail->id];
    }

    /**
     * تنظيف السجل: يحذف المرسَل وحده ولا يمسّ المعلّق أبداً.
     *
     * الشرط `whereNotNull('sent_at')` هو الفرق بين تنظيفٍ وإلغاءِ محاكاةٍ
     * جارية عن طريق الخطأ، ولذلك هو في الاستعلام لا في الواجهة: زرٌّ في
     * المتصفح يمكن أن يُستدعى مساره مباشرةً.
     */
    public function clearSentOutbox()
    {
        return ['deleted' => OutboxEmail::whereNotNull('sent_at')->delete()];
    }

    public function emailChrome()
    {
        return Setting::chromeValues();
    }

    public function updateEmailChrome(Request $request)
    {
        $data = $request->validate([
            'email_header' => 'nullable|string|max:500',
            'email_footer' => 'nullable|string|max:1000',
            'email_subject_prefix' => 'nullable|string|max:120',
            'email_signature' => 'nullable|string|max:1000',
        ]);

        return Setting::putChrome($data);
    }
}
