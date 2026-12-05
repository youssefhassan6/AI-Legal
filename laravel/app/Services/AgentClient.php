<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * عميل خدمة الـ AI Agent (FastAPI) — مصدر الحقيقة للمهمات والمستندات والتقييم.
 */
class AgentClient
{
    private string $base;

    public function __construct()
    {
        $this->base = rtrim(config('services.agent.url'), '/');
    }

    /**
     * كل نداء للـ Agent يمر من هنا حتى لا ينسى أي موضع ترويسة المصادقة.
     *
     * The agent only enforces the key when it has one configured, so an empty
     * value here is harmless — it keeps a local checkout with no .env working.
     */
    private function request(int $timeout = 15): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout($timeout)
            ->withHeaders(array_filter([
                'X-Agent-Key' => config('services.agent.key'),
            ]));
    }

    public function isUp(): bool
    {
        try {
            return $this->request(5)->get("{$this->base}/health")->ok();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * كتالوج المحاكاة المتاحة.
     */
    public function simulations(): array
    {
        return Cache::remember('agent.simulations', 300, fn () =>
            $this->request(15)->get("{$this->base}/simulations")->throw()->json('items', [])
        );
    }

    public function simulation(string $sim): array
    {
        return Cache::remember("agent.sim.{$sim}", 300, fn () =>
            $this->request(15)->get("{$this->base}/simulations/{$sim}")->throw()->json()
        );
    }

    /**
     * مهام المحاكاة مرتّبة. الأيام تأتي من المحتوى: محاكاة من ثلاثة أيام لا
     * يجوز أن تفقد يومها الثالث لأن المفتاحين `day_1`/`day_2` مكتوبان نصاً.
     */
    public function missions(string $sim = 'builtin'): array
    {
        return Cache::remember("agent.sim.{$sim}.missions", 300, function () use ($sim) {
            $days = $this->request(15)
                ->get("{$this->base}/simulations/{$sim}/missions")
                ->throw()
                ->json('days', []);

            ksort($days, SORT_NUMERIC);

            return array_merge(...array_values($days) ?: [[]]);
        });
    }

    public function mission(int $id, string $sim = 'builtin'): array
    {
        return Cache::remember("agent.sim.{$sim}.mission.{$id}", 300, fn () =>
            $this->request(15)
                ->get("{$this->base}/simulations/{$sim}/missions/{$id}")
                ->throw()
                ->json()
        );
    }

    public function documents(string $sim = 'builtin'): array
    {
        return Cache::remember("agent.sim.{$sim}.documents", 300, function () use ($sim) {
            $docs = $this->request(15)
                ->get("{$this->base}/simulations/{$sim}/documents")
                ->throw()
                ->json();

            return collect($docs)->keyBy('id')->all();
        });
    }

    public function characters(string $sim): array
    {
        return $this->request(15)
            ->get("{$this->base}/simulations/{$sim}/characters")
            ->throw()
            ->json('items', []);
    }

    /**
     * أي كتابة على التأليف. تُبطِل ذاكرة هذه المحاكاة فوراً — التخزين المؤقت
     * 300 ثانية هو ما يجعل تعديلاً محفوظاً يبدو وكأنه لم يُحفظ.
     *
     * @throws RuntimeException برسالة الـ Agent العربية كما هي.
     */
    public function writeSimulation(string $method, string $path, array $payload = []): array
    {
        $response = $this->request(20)->send(
            $method,
            "{$this->base}/admin/simulations{$path}",
            $payload ? ['json' => $payload] : [],
        );

        if ($response->failed()) {
            throw new AgentWriteException(
                $this->detail($response, 'فشل حفظ المحاكاة.'),
                $response->status(),
                $response->json() ?? [],
            );
        }

        Cache::forget('agent.simulations');

        return $response->json() ?? [];
    }

    /**
     * معرّف المحاكاة التي وُلّدت من تعديلات الرسائل القديمة، أو null.
     * غير مخزَّنة مؤقتاً: تُسأل مرة واحدة في عمر التثبيت.
     */
    public function legacyOverrideSimulation(): ?string
    {
        return $this->request(15)
            ->get("{$this->base}/admin/simulations/legacy-overrides")
            ->throw()
            ->json('simulation_id');
    }

    /**
     * تُنادى بعد كل كتابة: مفاتيح هذه المحاكاة وحدها، لا مسح شامل.
     */
    public function forgetSimulation(string $sim): void
    {
        Cache::forget('agent.simulations');
        Cache::forget("agent.sim.{$sim}");
        Cache::forget("agent.sim.{$sim}.missions");
        Cache::forget("agent.sim.{$sim}.documents");

        // المهام مخزَّنة بمفتاح لكل رقم؛ السقف هو حد المحاكاة نفسه.
        for ($id = 1; $id <= 30; $id++) {
            Cache::forget("agent.sim.{$sim}.mission.{$id}");
        }
    }

    private function detail(\Illuminate\Http\Client\Response $response, string $fallback): string
    {
        $detail = $response->json('detail');

        return is_string($detail) ? $detail : $fallback;
    }

    /**
     * يقيّم رد المتدرب عبر /simulate (بدون session_id — تتبع التقدم مسؤولية Laravel).
     */
    public function evaluate(int $missionId, string $subject, string $body, string $sim = 'builtin'): array
    {
        $response = $this->request(90)->post("{$this->base}/simulate", [
            'simulation_id' => $sim,
            'mission_id' => $missionId,
            'subject' => $subject ?: null,
            'body' => $body,
        ]);

        if ($response->failed()) {
            throw new RuntimeException(
                $response->json('detail') ?? 'Agent evaluation failed.'
            );
        }

        return $response->json();
    }
}
