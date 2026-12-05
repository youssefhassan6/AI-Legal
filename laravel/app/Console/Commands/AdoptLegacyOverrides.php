<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\Trainee;
use App\Services\AgentClient;
use App\Services\SimulationEngine;
use Illuminate\Console\Command;

/**
 * ينقل المتدربين القائمين إلى المحاكاة التي وُلّدت من تعديلات الرسائل القديمة.
 *
 * الـ Agent يصبّ التعديلات في محاكاة مستقلة عند إقلاعه؛ هذا الأمر يكمل النصف
 * الذي لا يراه الـ Agent — جدول المتدربين. يُنادى من deploy.sh بعد migrate،
 * وترتيب deploy.sh يضمن أن الـ Agent قد أُعيد تشغيله قبله.
 *
 * لماذا أمر لا هجرة قاعدة بيانات: الهجرة كانت ستنادي خدمةً تُعاد تشغيلها في نفس
 * السكربت — رهانٌ على التوقيت. الفشل هنا لا يوقف النشر، ولا يُكتب مفتاح الحارس
 * إلا عند النجاح، فتعيد المحاولةَ دورةُ cron التالية.
 */
class AdoptLegacyOverrides extends Command
{
    protected $signature = 'sim:adopt-legacy-overrides';

    protected $description = 'ينقل المتدربين القائمين إلى المحاكاة المُرحَّلة من تعديلات الرسائل';

    public const GUARD_KEY = 'legacy_overrides_adopted_at';

    public function handle(AgentClient $agent): int
    {
        // القراءة والكتابة على الصف مباشرةً لا عبر Setting::put: تلك تفرض قائمة
        // مفاتيح مسموحة عمداً (إعدادات يحرّرها المشرف)، وهذا علامة داخلية
        // لمرّة واحدة لا إعداد.
        if (Setting::where('key', self::GUARD_KEY)->exists()) {
            $this->info('نُفِّذ سابقاً — لا شيء ليُعمل.');

            return self::SUCCESS;
        }

        try {
            $simulationId = $agent->legacyOverrideSimulation();
        } catch (\Throwable $e) {
            // الـ Agent قد يكون في منتصف إعادة التشغيل؛ المحاولة القادمة تكفي.
            $this->warn('تعذّر سؤال الـ Agent — ستُعاد المحاولة في النشر القادم.');

            return self::SUCCESS;
        }

        if (! $simulationId) {
            // لا تعديلات كانت قائمة: الجميع يبقى على القضية المدمجة.
            $this->markDone();
            $this->info('لا تعديلات سابقة — الجميع على القضية المدمجة.');

            return self::SUCCESS;
        }

        $moved = Trainee::where('simulation_id', SimulationEngine::DEFAULT_SIMULATION)
            ->update(['simulation_id' => $simulationId]);

        Trainee::where('simulation_id', $simulationId)
            ->each(fn (Trainee $t) => $t->attempts()->update(['simulation_id' => $simulationId]));

        $this->markDone();

        $this->info("نُقل {$moved} متدرباً إلى {$simulationId}.");

        return self::SUCCESS;
    }

    private function markDone(): void
    {
        Setting::updateOrCreate(
            ['key' => self::GUARD_KEY],
            ['value' => now()->toIso8601String()],
        );
    }
}
