<?php

namespace App\Http\Controllers;

use App\Models\Mailbox;
use App\Services\AgentClient;
use App\Services\MailboxProbe;
use App\Services\Mailboxes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * إدارة صناديق البريد من اللوحة.
 *
 * الصناديق نقلٌ تملكه Laravel، لا محتوى يملكه الـ Agent — ولذلك تُدار هنا
 * ولا تُرسَل إليه. ما يعرفه الـ Agent عن الصندوق هو عنوانه فقط، مكتوباً في
 * شخصية المحاكاة؛ أما المضيف والاعتماد فلا يعبران هذا الحد أبداً.
 */
class MailboxController extends Controller
{
    public function __construct(
        private MailboxProbe $probe,
        private AgentClient $agent,
    ) {
    }

    /**
     * صناديق البيئة وصناديق اللوحة في قائمة واحدة، لأن المشرف يسأل "ما
     * الصناديق المتاحة؟" لا "أين خُزِّن كل صندوق؟". الفرق يظهر في `source`
     * وحده: صندوق البيئة يُعرض ولا يُحرَّر من هنا.
     */
    public function index()
    {
        $rows = Mailbox::orderBy('address')->get()->keyBy('address');

        $items = collect(Mailboxes::all())->map(function (array $account, string $address) use ($rows) {
            $row = $rows->get($address);

            return [
                'address' => $address,
                'source' => $account['source'] ?? 'env',
                'id' => $row?->id,
                'username' => $account['imap']['username'] ?? null,
                'smtp_host' => $account['smtp']['host'] ?? null,
                'smtp_port' => $account['smtp']['port'] ?? null,
                'imap_host' => $account['imap']['host'] ?? null,
                'imap_port' => $account['imap']['port'] ?? null,
                'ews_endpoint' => $account['ews']['endpoint'] ?? null,
                'active' => $row ? $row->active : true,
                // لا كلمة مرور ولا جزء منها: وجودها من عدمه هو كل ما تحتاجه اللوحة.
                'has_password' => (bool) ($account['imap']['password'] ?? ''),
                'last_checked_at' => $row?->last_checked_at,
                'last_check_ok' => $row?->last_check_ok,
                'last_check_error' => $row?->last_check_error,
            ];
        })->values();

        return ['transport' => Mailboxes::transport(), 'items' => $items->all()];
    }

    public function store(Request $request)
    {
        $data = $this->rules($request);

        return response()->json(Mailbox::create($data)->only(['id', 'address']), 201);
    }

    public function update(Request $request, Mailbox $mailbox)
    {
        $data = $this->rules($request, $mailbox);

        // كلمة مرور فارغة في التعديل تعني "اتركها كما هي" لا "امحُها": اللوحة
        // لا تستطيع إعادة عرضها، فإرسال الحقل فارغاً هو الحالة الطبيعية لكل
        // تعديل لا يخص كلمة المرور.
        if (! ($data['password'] ?? null)) {
            unset($data['password']);
        }

        $mailbox->update($data);

        return $mailbox->only(['id', 'address']);
    }

    /**
     * الحذف ممنوع ما دامت شخصية ترسل منه: العنوان مكتوب في محاكاة عند الـ Agent،
     * وحذف الصندوق من تحته يعني بريداً يُرسل من المرسِل الافتراضي ورداً يُنتظر
     * في صندوق لا يستقصيه أحد.
     */
    public function destroy(Mailbox $mailbox)
    {
        if ($users = $this->boundCharacters($mailbox->address)) {
            return response()->json([
                'message' => 'لا يمكن حذف صندوق مربوط بشخصيات: ' . implode('، ', $users) . '.',
                'characters' => $users,
            ], 422);
        }

        $mailbox->delete();

        return ['deleted' => $mailbox->id];
    }

    /**
     * فحص الاتصال. يُخزَّن نتيجته على الصف ليبقى الجواب معروضاً بعد إعادة
     * تحميل الصفحة — سؤال "هل كان يعمل؟" يُطرح غالباً بعد يوم من الفحص.
     */
    public function test(Mailbox $mailbox)
    {
        return $this->respondToProbe($mailbox->toAccount(), $mailbox);
    }

    /**
     * فحص صندوق بيئة بعنوانه: لا صف له في الجدول، ولا نتيجة تُخزَّن.
     */
    public function testAddress(Request $request)
    {
        $data = $request->validate(['address' => 'required|string|max:200']);
        $account = Mailboxes::find($data['address']);

        if (! $account) {
            return response()->json(['message' => 'صندوق البريد غير مهيَّأ في النظام.'], 404);
        }

        return $this->respondToProbe($account);
    }

    private function respondToProbe(array $account, ?Mailbox $mailbox = null)
    {
        $result = $this->probe->run($account);

        $mailbox?->forceFill([
            'last_checked_at' => now(),
            'last_check_ok' => $result['ok'],
            'last_check_error' => collect($result['checks'])
                ->filter(fn ($check) => ! $check['ok'])
                ->map(fn ($check, $channel) => strtoupper($channel) . ': ' . $check['error'])
                ->implode(' | ') ?: null,
        ])->save();

        return $result + ['address' => $account['address'] ?? null];
    }

    /**
     * @return list<string> أسماء الشخصيات المربوطة بهذا العنوان عبر الكتالوج
     */
    private function boundCharacters(string $address): array
    {
        $address = strtolower($address);
        $names = [];

        try {
            foreach ($this->agent->simulations() as $simulation) {
                foreach ($this->agent->characters($simulation['id']) as $character) {
                    if (strtolower((string) ($character['mailbox'] ?? '')) === $address) {
                        $names[] = "{$character['name']} ({$simulation['name']})";
                    }
                }
            }
        } catch (\Throwable) {
            // الـ Agent غير متاح: لا نعرف من يستعمل الصندوق، فالحذف يُمنع.
            // "لا أدري" هنا يجب أن تعني "لا" — الخطأ في الاتجاه الآخر يكسر
            // محاكاةً تعمل.
            return ['تعذّر التحقق — خدمة الـ Agent غير متاحة'];
        }

        return $names;
    }

    /** @return array<string,mixed> */
    private function rules(Request $request, ?Mailbox $mailbox = null): array
    {
        return $request->validate([
            'address' => [
                'required', 'email', 'max:200',
                Rule::unique('mailboxes', 'address')->ignore($mailbox?->id),
            ],
            'username' => 'nullable|string|max:200',
            'password' => ($mailbox ? 'nullable' : 'required') . '|string|max:400',
            'smtp_host' => 'nullable|string|max:200',
            'smtp_port' => 'nullable|integer|min:1|max:65535',
            'imap_host' => 'nullable|string|max:200',
            'imap_port' => 'nullable|integer|min:1|max:65535',
            'ews_endpoint' => 'nullable|url|max:300',
            'active' => 'nullable|boolean',
        ], [
            'address.required' => 'عنوان البريد مطلوب.',
            'address.email' => 'عنوان البريد غير صالح.',
            'address.unique' => 'هذا الصندوق مضاف بالفعل.',
            'password.required' => 'كلمة مرور الصندوق مطلوبة.',
            'ews_endpoint.url' => 'نقطة نهاية EWS يجب أن تكون رابطاً صالحاً.',
        ]);
    }
}
