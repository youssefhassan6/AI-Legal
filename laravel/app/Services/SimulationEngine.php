<?php

namespace App\Services;

use App\Mail\CharacterEmail;
use App\Models\OutboxEmail;
use App\Models\Setting;
use App\Models\Trainee;
use App\Services\Ews\EwsMailer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SimulationEngine
{
    public const DEFAULT_SIMULATION = 'builtin';

    // كان هنا `FINAL_MISSION = 8`، نسخةٌ ثانية من حقيقة يملكها الـ Agent. مع
    // المحاكاة المؤلَّفة صار لكل قضية طولها، فلم يعد للثابت معنى — والنهاية
    // تُقرأ الآن من `next_mission_id` في رد التقييم: صاحب المحتوى وحده يعرف
    // أين تنتهي محاكاته. (كان المبدأ #12 يوثّق التكرار؛ صار يوثّق زواله.)

    // EwsMailer له مُنشئ افتراضي؛ الحاوية تحقنه، وتستبدله اختبارات EWS بنسخة
    // ذات عميل وهمي. new-in-initializer (PHP 8.1+) يبقي الإنشاء اليدوي ممكناً.
    public function __construct(
        private AgentClient $agent,
        private EwsMailer $ewsMailer = new EwsMailer(),
    ) {
    }

    private function scheduleAt(Carbon $base, ?array $cfg = null): Carbon
    {
        $cfg ??= Setting::all_values();

        if ((int) ($cfg['instant_mode'] ?? 0) === 1) {
            return now();
        }

        return WorkingHours::shift($base, $cfg);
    }

    public function registerTrainee(
        string $email,
        string $name,
        string $simulationId = self::DEFAULT_SIMULATION,
    ): Trainee {
        $trainee = Trainee::create([
            'email' => strtolower(trim($email)),
            'name' => trim($name),
            'simulation_id' => $simulationId,
        ]);
        $cfg = Setting::all_values();

        // تبدأ من 1 دائماً: معرّف المهمة هو موضعها، والمواضع متصلة من 1 بحكم
        // المخزن (إعادة الترتيب تعيد الترقيم). سؤال الـ Agent عن أول مهمة نداءٌ
        // إضافي على كل تسجيل ليجيب عمّا يضمنه شكل البيانات أصلاً.
        $this->queueMissionEmail($trainee, 1, $this->scheduleAt(now(), $cfg));

        return $trainee;
    }

    public function queueMissionEmail(Trainee $trainee, int $missionId, ?Carbon $baseTime = null): OutboxEmail
    {
        $mission = $this->agent->mission($missionId, $trainee->simulation_id);
        $sendAt = $this->scheduleAt($baseTime ?? now());

        return OutboxEmail::create([
            'trainee_id' => $trainee->id,
            'simulation_id' => $trainee->simulation_id,
            'mission_id' => $missionId,
            'kind' => 'mission',
            'to_email' => $trainee->email,
            'from_name' => $this->fromName($mission['email']['from']),
            'from_email' => $this->fromEmail($mission['email']['from']),
            'subject' => $mission['email']['subject'],
            'body' => $this->greeting($trainee->name) . $mission['email']['body'],
            'attachments' => collect($mission['attachments'] ?? [])->pluck('id')->all(),
            'send_after' => $sendAt,
        ]);
    }

    /**
     * يعالج رد متدرب وارداً: تقييم عبر الـ Agent، حفظ المحاولة، وجدولة رد الشخصية والمهمة التالية.
     */
    /**
     * $mailbox هو الصندوق الذي وصل إليه الرد (خالد/عبدالله/فهد) — للتشخيص فقط.
     * التقييم متعمَّد ألا يشترط مطابقته لشخصية المهمة الحالية: متدرب يرد على
     * سلسلة قديمة يجب أن يُقيَّم لا أن يختفي رده بلا أثر في لوحة الإدارة.
     */
    public function processIncoming(string $fromEmail, string $subject, string $body, ?string $mailbox = null): ?array
    {
        $trainee = Trainee::where('email', strtolower(trim($fromEmail)))->first();

        if (! $trainee || $trainee->completed || trim($body) === '') {
            return null;
        }

        $missionId = $trainee->current_mission;
        $result = $this->agent->evaluate($missionId, $subject, $body, $trainee->simulation_id);

        $trainee->attempts()->create([
            'simulation_id' => $trainee->simulation_id,
            'mission_id' => $missionId,
            'subject' => $subject,
            'body' => $body,
            'score' => $result['score'],
            'status' => $result['status'],
            'competencies' => $result['competencies'],
            'feedback' => $result['feedback'],
            'next_action' => $result['next_action'],
            // Defaults to false so a newer dashboard paired with an older
            // agent that does not send the field keeps working.
            'injection_flagged' => (bool) ($result['injection_flagged'] ?? false),
        ]);

        $cfg = Setting::all_values();
        $replyAt = $this->scheduleAt(
            now()->addMinutes($cfg['reply_delay_minutes']), $cfg
        );

        OutboxEmail::create([
            'trainee_id' => $trainee->id,
            'simulation_id' => $trainee->simulation_id,
            'mission_id' => $missionId,
            'kind' => 'reply',
            'to_email' => $trainee->email,
            'from_name' => $result['reply']['from']
                ? $this->fromName($result['reply']['from'])
                : 'الزمخشري ومشاركوه',
            // العنوان من بيانات المهمة لا من مخرجات النموذج: `reply.from` نصٌّ
            // يولّده النموذج (prompt_builder.py:163)، ولو حدّد هو الصندوق لصار
            // بوسع محتوى الرد أن يختار الحساب الذي نصادق به ونرسل باسمه.
            'from_email' => $this->characterEmail($missionId, $trainee->simulation_id),
            'subject' => $result['reply']['subject'],
            'body' => $result['reply']['body'],
            'attachments' => [],
            'send_after' => $replyAt,
        ]);

        if (in_array($result['status'], ['excellent', 'average'], true)) {
            // `next_mission_id === null` على حالة ناجحة يعني أن الـ Agent لا
            // يعرف مهمةً بعد هذه — أي أنها آخر مهمة في محاكاة هذا المتدرب.
            // مفتاح غائب تماماً (Agent أقدم) يُعامل كأنه لا يعرف، فيتوقف
            // التقدم بدل أن يُرسَل بريد لمهمة غير موجودة.
            $nextMissionId = $result['next_mission_id'] ?? null;

            if ($nextMissionId === null) {
                $trainee->update(['completed' => true]);
            } else {
                $trainee->update(['current_mission' => $nextMissionId]);
                $this->queueMissionEmail(
                    $trainee,
                    $nextMissionId,
                    $replyAt->copy()->addMinutes($cfg['next_mission_gap_minutes']),
                );
            }
        }

        $via = $mailbox ? " via {$mailbox}" : '';
        Log::info("processed reply from {$fromEmail}{$via}: mission {$missionId} -> {$result['score']} ({$result['status']})");

        return $result;
    }

    /**
     * يرسل رسائل الـ outbox المستحقة. يعيد عدد المرسل.
     */
    public function dispatchDue(): int
    {
        // مستندات كل محاكاة تُجلب مرة واحدة لكل دفعة، لا مرة لكل رسالة: طابور
        // فيه عشرون رسالة من ثلاث محاكاة يعني ثلاثة نداءات لا عشرين.
        $documents = [];
        $sent = 0;

        foreach (OutboxEmail::due()->orderBy('send_after')->get() as $item) {
            // حجز ذري للصف: عملية واحدة فقط تفوز بالإرسال حتى مع تزامن
            // الجدولة مع أزرار الإرسال اليدوي
            $claimed = OutboxEmail::whereKey($item->id)
                ->whereNull('sent_at')
                ->update(['sent_at' => now(), 'delivery' => 'sending']);

            if (! $claimed) {
                continue;
            }

            // FR-009: رسائل المهام المكتوبة مسبقاً تعتمد أحدث نص عند الإرسال
            if ($item->kind === 'mission') {
                $this->refreshMissionContent($item);
            }

            try {
                $transport = Mailboxes::transport();

                $sim = $item->simulation_id ?: self::DEFAULT_SIMULATION;

                if ($transport === 'ews') {
                    // القناة الوحيدة السالكة حين تُحجب منافذ SMTP/IMAP: EWS/443.
                    $documents[$sim] ??= $this->agent->documents($sim);
                    $attachments = $this->resolveAttachments($item, $documents[$sim]);

                    $this->ewsMailer->send($item, $attachments);
                    OutboxEmail::whereKey($item->id)->update(['delivery' => 'ews']);
                } elseif (config('services.mailer_configured')) {
                    $documents[$sim] ??= $this->agent->documents($sim);
                    $attachments = $this->resolveAttachments($item, $documents[$sim]);

                    // صندوق الشخصية إن كان معرَّفاً، وإلا المرسِل الافتراضي —
                    // العنوان الذي لا يقابله حساب مضبوط يجب ألا يوقف الطابور.
                    Mail::mailer(Mailboxes::mailerFor($item->from_email))
                        ->to($item->to_email)
                        ->send(new CharacterEmail($item, $attachments));

                    OutboxEmail::whereKey($item->id)->update(['delivery' => 'smtp']);
                } else {
                    OutboxEmail::whereKey($item->id)->update(['delivery' => 'dry-run']);
                }

                $sent++;
            } catch (\Throwable $e) {
                // فشل الإرسال: إعادة الرسالة إلى الطابور لمحاولة قادمة
                OutboxEmail::whereKey($item->id)->update(['sent_at' => null, 'delivery' => null]);
                Log::error("failed to send outbox #{$item->id}: {$e->getMessage()}");
            }
        }

        return $sent;
    }

    /** يحوّل معرّفات مرفقات الصف إلى مستندات فعلية، متجاهلاً غير الموجود. */
    private function resolveAttachments(OutboxEmail $item, array $documents): array
    {
        $sim = $item->simulation_id ?: self::DEFAULT_SIMULATION;

        return collect($item->attachments)
            ->map(fn ($id) => $documents[$id] ?? null)
            ->filter()
            // معرّف المستند فريد داخل محاكاته لا عبر الكتالوج: قضيتان فيهما
            // `case_summary` أمر متوقَّع، وبدون هذا الوسم يخدم ملف PDF واحد
            // القضيتين معاً.
            ->map(fn ($doc) => $doc + ['simulation_id' => $sim])
            ->values()
            ->all();
    }

    private function fromName(string $from): string
    {
        return trim(explode('<', $from)[0]);
    }

    /**
     * يستخرج العنوان من "خالد <khalid@zamakhchary.com>".
     *
     * كان هذا الجزء يُرمى: تُبنى الترويسة من mail.from.address فيصل المتدرب
     * ثلاثُ شخصيات من عنوان واحد. يعيد '' إن لم يكن هناك عنوان بين قوسين —
     * وعندها يرجع CharacterEmail إلى العنوان الافتراضي.
     */
    private function fromEmail(string $from): string
    {
        if (preg_match('/<([^>]+)>/', $from, $m)) {
            return strtolower(trim($m[1]));
        }

        // صيغة بلا قوسين: العنوان وحده، أو اسم عرض فقط بلا عنوان إطلاقاً.
        $bare = trim($from);

        return str_contains($bare, '@') ? strtolower($bare) : '';
    }

    private function greeting(string $name): string
    {
        return $name !== '' ? "الأستاذ/ة {$name} المحترم/ة،\n\n" : '';
    }

    /**
     * عنوان الشخصية صاحبة المهمة، من data/missions.json عبر الـ Agent.
     * تعذُّر الوصول للـ Agent يعيد '' فيُرسَل الرد من الصندوق الافتراضي —
     * رسالة من العنوان الخطأ أهون من رد لا يصل المتدرب أبداً.
     */
    private function characterEmail(int $missionId, string $sim = self::DEFAULT_SIMULATION): string
    {
        try {
            return $this->fromEmail($this->agent->mission($missionId, $sim)['email']['from'] ?? '');
        } catch (\Throwable $e) {
            Log::warning("could not resolve sender mailbox for mission {$missionId}: {$e->getMessage()}");

            return '';
        }
    }

    /**
     * يعيد حل نص رسالة المهمة من المحتوى الفعّال قبيل الإرسال مباشرةً (FR-009).
     * يبقى المحتوى المخزَّن احتياطياً إن تعذّر الوصول للـ Agent.
     */
    private function refreshMissionContent(OutboxEmail $item): void
    {
        try {
            // من محاكاة الصف نفسه، لا من صف المتدرب: الصف لقطةٌ قائمة بذاتها.
            $sim = $item->simulation_id ?: self::DEFAULT_SIMULATION;
            $email = $this->agent->mission($item->mission_id, $sim)['email'] ?? null;

            if (! $email) {
                return;
            }

            $item->from_name = $this->fromName($email['from'] ?? $item->from_name);
            $item->from_email = $this->fromEmail($email['from'] ?? '') ?: $item->from_email;
            $item->subject = $email['subject'] ?? $item->subject;
            $item->body = $this->greeting($item->trainee->name ?? '') . ($email['body'] ?? '');
            $item->save();
        } catch (\Throwable $e) {
            Log::warning("mission content refresh failed for outbox #{$item->id}: {$e->getMessage()}");
        }
    }
}
