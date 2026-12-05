<?php

namespace App\Http\Controllers;

use App\Models\Trainee;
use App\Services\AgentClient;
use App\Services\AgentWriteException;
use App\Services\Mailboxes;
use Illuminate\Http\Request;

/**
 * تأليف المحاكاة من اللوحة — وسيطٌ إلى الـ Agent، وحارسٌ لما لا يعرفه الـ Agent.
 *
 * القسمة مقصودة: المحتوى يملكه الـ Agent (data/)، وعدد المتدربين وخريطة صناديق
 * البريد يملكهما Laravel (قاعدة البيانات وconfig/mailboxes.php). لا أحد من
 * الطرفين يستطيع وحده الإجابة عن "هل يجوز حذف هذه المحاكاة؟" أو "هل هذه الشخصية
 * قابلة للإرسال؟" — فالحراسة موزَّعة على نفس الخط الفاصل بدل نسخ خريطة الصناديق
 * إلى الـ Agent.
 */
class SimulationController extends Controller
{
    public function __construct(private AgentClient $agent)
    {
    }

    // ------------------------------------------------------------- الكتالوج

    public function index()
    {
        return $this->guarded(function () {
            $counts = Trainee::selectRaw('simulation_id, count(*) as total')
                ->groupBy('simulation_id')
                ->pluck('total', 'simulation_id');

            $items = collect($this->agent->simulations())->map(fn (array $sim) => $sim + [
                'trainees_count' => (int) ($counts[$sim['id']] ?? 0),
            ]);

            return ['items' => $items->values()->all()];
        });
    }

    public function show(string $sim)
    {
        return $this->guarded(function () use ($sim) {
            $simulation = $this->agent->simulation($sim);

            // ثغرات الـ Agent (اكتمال المحتوى) + ثغرة Laravel (تهيئة الصندوق)
            // في قائمة واحدة: المشرف يريد قائمة نواقص، لا رحلتين بين شاشتين.
            $simulation['validation']['gaps'] = array_merge(
                $simulation['validation']['gaps'] ?? [],
                $this->mailboxGaps($simulation),
            );
            $simulation['validation']['publishable'] = empty($simulation['validation']['gaps']);

            return $simulation;
        });
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|min:2|max:200',
            'description' => 'nullable|string|max:2000',
        ], [
            'name.required' => 'اسم المحاكاة مطلوب.',
        ]);

        return $this->write('POST', '', $data, $request, success: 201);
    }

    public function update(Request $request, string $sim)
    {
        $data = $request->validate([
            'name' => 'nullable|string|min:2|max:200',
            'description' => 'nullable|string|max:2000',
        ]);

        return $this->write('PUT', "/{$sim}", $data, $request, $sim);
    }

    /**
     * الحذف ممنوع ما دام أي متدرب مسنداً إليها — بمن فيهم من أكملها: محاولاته
     * تشير إلى محتوى لا يجوز أن يختفي من تحتها.
     */
    public function destroy(Request $request, string $sim)
    {
        $assigned = Trainee::where('simulation_id', $sim)->count();

        if ($assigned > 0) {
            return response()->json([
                'message' => "لا يمكن حذف محاكاة مسنَدة إلى {$assigned} متدرباً.",
                'trainees_count' => $assigned,
            ], 422);
        }

        return $this->write('DELETE', "/{$sim}", [], $request, $sim);
    }

    public function duplicate(Request $request, string $sim)
    {
        $data = $request->validate([
            'name' => 'required|string|min:2|max:200',
        ], [
            'name.required' => 'اسم النسخة الجديدة مطلوب.',
        ]);

        return $this->write('POST', "/{$sim}/duplicate", $data, $request, success: 201);
    }

    public function publish(Request $request, string $sim)
    {
        return $this->guarded(function () use ($request, $sim) {
            $gaps = $this->mailboxGaps($this->agent->simulation($sim));

            if ($gaps) {
                return response()->json([
                    'message' => 'لا يمكن نشر المحاكاة.',
                    'gaps' => $gaps,
                ], 422);
            }

            return $this->write('POST', "/{$sim}/publish", [], $request, $sim);
        });
    }

    public function unpublish(Request $request, string $sim)
    {
        return $this->write('POST', "/{$sim}/unpublish", [], $request, $sim);
    }

    // ------------------------------------------------- القضية الكاملة (سرّية)

    /**
     * تحرير حقيقة القضية. تعديل جزئي: ما لا يُرسَل لا يُمَس في الـ Agent.
     *
     * لا يوجد مقابلٌ لها في مسار التسليم: هذا المسار خلف `auth` + `admin`،
     * والمتدرب لا يملك مساراً في هذا النظام أصلاً — تجربته بريدٌ فقط. القيود
     * هنا شكلية (أنواع وأحجام) لأن قواعد المعنى (تكرار معرّف واقعة، كشف واقعة
     * خفيّة) يملكها الـ Agent، وتكرارها هنا يعني نسختين تفترقان بصمت.
     */
    public function updateFullCase(Request $request, string $sim)
    {
        $rules = [
            'summary' => 'nullable|string|max:12000',
            'background' => 'nullable|string|max:12000',
            'legal_analysis' => 'nullable|string|max:12000',
            'correct_position' => 'nullable|string|max:12000',
            'strategy' => 'nullable|string|max:12000',
            'expected_resolution' => 'nullable|string|max:12000',

            'parties' => 'nullable|array|max:20',
            'parties.*.key' => 'nullable|string|max:40',
            'parties.*.name' => 'required|string|max:120',
            'parties.*.role' => 'nullable|string|max:200',
            'parties.*.description' => 'nullable|string|max:1500',

            'timeline' => 'nullable|array|max:60',
            'timeline.*.date' => 'nullable|string|max:60',
            'timeline.*.event' => 'required|string|max:1500',

            'facts' => 'nullable|array|max:60',
            'facts.*.id' => 'required|string|max:60|regex:/^[a-z0-9_-]+$/',
            'facts.*.text' => 'required|string|max:1500',
            'facts.*.hidden' => 'nullable|boolean',
        ];

        // ثماني قوائم نصية بنفس القيد؛ كتابتها ستة عشر سطراً متطابقاً يخفي
        // الاختلاف الحقيقي في القواعد أعلاه.
        foreach ([
            'legal_issues', 'applicable_laws', 'key_clauses', 'evidence',
            'claims', 'defenses', 'risks', 'common_mistakes',
        ] as $field) {
            $rules[$field] = 'nullable|array|max:40';
            $rules["{$field}.*"] = 'string|max:1500';
        }

        $data = $request->validate($rules, [
            'facts.*.id.required' => 'معرّف الواقعة مطلوب.',
            'facts.*.id.regex' => 'معرّف الواقعة بحروف إنجليزية صغيرة وأرقام فقط.',
            'facts.*.text.required' => 'نص الواقعة مطلوب.',
            'parties.*.name.required' => 'اسم الطرف مطلوب.',
            'timeline.*.event.required' => 'وصف الحدث مطلوب.',
        ]);

        return $this->write('PUT', "/{$sim}/full-case", $data, $request, $sim);
    }

    // ------------------------------------------------------------- الطاقم

    public function mailboxes(Request $request, string $sim)
    {
        return $this->guarded(function () use ($sim) {
            $bound = collect($this->agent->characters($sim))->pluck('mailbox')->map(
                fn ($address) => strtolower((string) $address)
            );

            // Mailboxes::all() لا config: الصناديق المضافة من اللوحة يجب أن
            // تُعرض للربط فور إضافتها، وإلا صار "أضفت الصندوق ولا أجده".
            $available = collect(Mailboxes::all())
                ->keys()
                ->reject(fn ($address) => $bound->contains(strtolower($address)))
                ->values();

            return ['items' => $available->all()];
        });
    }

    public function storeCharacter(Request $request, string $sim)
    {
        return $this->write(
            'POST', "/{$sim}/characters", $this->characterData($request, true), $request, $sim, 201
        );
    }

    public function updateCharacter(Request $request, string $sim, string $key)
    {
        return $this->write(
            'PUT', "/{$sim}/characters/{$key}", $this->characterData($request, false), $request, $sim
        );
    }

    public function destroyCharacter(Request $request, string $sim, string $key)
    {
        return $this->write('DELETE', "/{$sim}/characters/{$key}", [], $request, $sim);
    }

    /**
     * صندوق البريد يُتحقق منه هنا لا في الـ Agent: التهيئة (المضيف والاعتماد)
     * ملك Laravel، وشخصية مربوطة بصندوق غير مهيَّأ تعني بريداً لا يُرسَل أبداً.
     */
    private function characterData(Request $request, bool $creating): array
    {
        $rules = [
            'key' => ($creating ? 'required' : 'nullable') . '|string|max:40|regex:/^[a-z0-9_-]+$/',
            'name' => ($creating ? 'required' : 'nullable') . '|string|max:120',
            'role' => 'nullable|string|max:200',
            'personality' => 'nullable|array|max:12',
            'personality.*' => 'string|max:200',
            'signature' => 'nullable|string|max:500',
            'mailbox' => ($creating ? 'required' : 'nullable') . '|string|max:200',
        ];

        $data = $request->validate($rules, [
            'key.required' => 'معرّف الشخصية مطلوب.',
            'key.regex' => 'معرّف الشخصية بحروف إنجليزية صغيرة وأرقام فقط.',
            'name.required' => 'اسم الشخصية مطلوب.',
            'mailbox.required' => 'يجب اختيار صندوق بريد للشخصية.',
        ]);

        if (! empty($data['mailbox']) && ! Mailboxes::find($data['mailbox'])) {
            abort(response()->json([
                'message' => 'صندوق البريد غير مهيَّأ في النظام.',
                'errors' => ['mailbox' => ['صندوق البريد غير مهيَّأ في النظام.']],
            ], 422));
        }

        return $data;
    }

    // ------------------------------------------------------------- المستندات

    public function storeDocument(Request $request, string $sim)
    {
        $data = $request->validate([
            'id' => 'required|string|max:60|regex:/^[a-z0-9_-]+$/',
            'title' => 'required|string|max:200',
            'content' => 'nullable|string|max:12000',
            // دلالة المستند: معرفةُ مقيّم لا نصُّ مرفق — لا تخرج في أي إسقاط تسليم.
            'significance' => 'nullable|string|max:12000',
        ], [
            'id.required' => 'معرّف المستند مطلوب.',
            'id.regex' => 'معرّف المستند بحروف إنجليزية صغيرة وأرقام فقط.',
            'title.required' => 'عنوان المستند مطلوب.',
            'content.max' => 'لا يمكن تجاوز 12000 محرف في المستند.',
        ]);

        return $this->write('POST', "/{$sim}/documents", $data, $request, $sim, 201);
    }

    public function updateDocument(Request $request, string $sim, string $doc)
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:200',
            'content' => 'nullable|string|max:12000',
            'significance' => 'nullable|string|max:12000',
        ]);

        return $this->write('PUT', "/{$sim}/documents/{$doc}", $data, $request, $sim);
    }

    public function destroyDocument(Request $request, string $sim, string $doc)
    {
        return $this->write('DELETE', "/{$sim}/documents/{$doc}", [], $request, $sim);
    }

    // ------------------------------------------------------------- المهام

    public function storeMission(Request $request, string $sim)
    {
        return $this->write('POST', "/{$sim}/missions", $this->missionData($request), $request, $sim, 201);
    }

    public function updateMission(Request $request, string $sim, int $mission)
    {
        return $this->write(
            'PUT', "/{$sim}/missions/{$mission}", $this->missionData($request), $request, $sim
        );
    }

    public function destroyMission(Request $request, string $sim, int $mission)
    {
        if ($blocked = $this->midRunGuard($sim)) {
            return $blocked;
        }

        return $this->write('DELETE', "/{$sim}/missions/{$mission}", [], $request, $sim);
    }

    public function reorderMissions(Request $request, string $sim)
    {
        if ($blocked = $this->midRunGuard($sim)) {
            return $blocked;
        }

        $data = $request->validate([
            'order' => 'required|array|min:1|max:30',
            'order.*' => 'integer|min:1',
        ]);

        return $this->write('PUT', "/{$sim}/missions/order", $data, $request, $sim);
    }

    /**
     * إعادة الترتيب أو الحذف تُعيد ترقيم المهام، و`current_mission` لمتدربٍ في
     * منتصف الطريق رقمٌ يشير إلى موضع — فيصير يشير إلى مهمة أخرى فجأة.
     */
    private function midRunGuard(string $sim): ?\Illuminate\Http\JsonResponse
    {
        $running = Trainee::where('simulation_id', $sim)->where('completed', false)->count();

        if ($running === 0) {
            return null;
        }

        return response()->json([
            'message' => "لا يمكن إعادة ترتيب المهام أو حذفها و{$running} متدرباً في منتصف هذه المحاكاة.",
            'trainees_count' => $running,
        ], 422);
    }

    private function missionData(Request $request): array
    {
        return $request->validate([
            'day' => 'nullable|integer|min:1|max:30',
            'character' => 'nullable|string|max:40',
            'title' => 'nullable|string|max:200',
            'subject' => 'nullable|string|max:300',
            'body' => 'nullable|string|max:12000',
            'attachments' => 'nullable|array|max:15',
            'attachments.*' => 'string|max:60',
            'goal' => 'nullable|string|max:2000',
            // مراجع إلى وقائع القضية الكاملة لا نسخٌ منها: المهمة تكشف بالمعرّف.
            'revealed_facts' => 'nullable|array|max:60',
            'revealed_facts.*' => 'string|max:60',
            'expected_behaviors' => 'nullable|array|max:20',
            'expected_behaviors.*' => 'string|max:1500',
            'critical_mistakes' => 'nullable|array|max:20',
            'critical_mistakes.*' => 'string|max:1500',
            'evaluation' => 'nullable|array|max:20',
            'evaluation.*' => 'string|max:500',
            'weights' => 'nullable|array',
            'weights.*' => 'numeric|min:0|max:1',
            'branching' => 'nullable|array',
        ], [
            'body.max' => 'لا يمكن تجاوز 12000 محرف في نص الرسالة.',
        ]);
    }

    // ------------------------------------------------------------- الأساس

    /**
     * كل كتابة تحمل هوية المشرف ورقم النسخة التي فُتح عليها المحرر.
     */
    private function write(
        string $method,
        string $path,
        array $data,
        Request $request,
        ?string $sim = null,
        int $success = 200,
    ) {
        return $this->guarded(function () use ($method, $path, $data, $request, $sim, $success) {
            $payload = array_filter(
                $data, fn ($value) => $value !== null
            ) + [
                'updated_by' => $request->user()?->email,
                'revision' => $request->integer('revision') ?: null,
            ];

            $result = $this->agent->writeSimulation($method, $path, $payload);

            if ($sim) {
                $this->agent->forgetSimulation($sim);
            }

            return response()->json($result, $success);
        });
    }

    /**
     * الـ Agent غير متاح ⇒ 502 بالعربية، ولا شيء يُحفظ محلياً. أخطاؤه المعروفة
     * (409 نسخة قديمة، 422 ثغرات نشر) تمر كما هي — رمزها وجسمها هما ما يتصرف
     * به المحرر.
     */
    private function guarded(\Closure $work)
    {
        try {
            return $work();
        } catch (AgentWriteException $e) {
            $body = $e->payload();
            $detail = $body['detail'] ?? null;

            return response()->json(
                (is_array($detail) ? $detail : []) + [
                    'message' => is_string($detail) ? $detail : $e->getMessage(),
                ] + $body,
                $e->status(),
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => 'خدمة الـ Agent غير متاحة.'], 502);
        }
    }

    /**
     * @return list<array{mission_id:null,field:string,message:string}>
     */
    private function mailboxGaps(array $simulation): array
    {
        $gaps = [];

        foreach ($simulation['characters'] ?? [] as $character) {
            if (! Mailboxes::find($character['mailbox'] ?? '')) {
                $gaps[] = [
                    'mission_id' => null,
                    'field' => "characters.{$character['key']}.mailbox",
                    'message' => "صندوق بريد الشخصية «{$character['name']}» غير مهيَّأ في النظام.",
                ];
            }
        }

        return $gaps;
    }
}
