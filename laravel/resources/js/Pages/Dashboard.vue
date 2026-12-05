<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';

const STATUS_AR = { excellent: 'ممتاز', average: 'متوسط', poor: 'ضعيف' };
const COMP_AR = {
    legal_analysis: 'تحليل قانوني',
    communication: 'تواصل',
    client_management: 'إدارة عميل',
    professionalism: 'منهجية',
};
const KIND_AR = { mission: 'بريد مهمة', reply: 'رد الشخصية' };
const TABS = [
    { id: 'trainees', label: 'المتدربون' },
    { id: 'requests', label: 'الطلبات' },
    { id: 'outbox', label: 'البريد' },
    { id: 'mailboxes', label: 'صناديق البريد' },
    { id: 'chrome', label: 'مظهر البريد' },
    { id: 'settings', label: 'الإعدادات' },
];
const REQ_STATUS_AR = { pending: 'قيد المراجعة', approved: 'مقبول', rejected: 'مرفوض' };
const WEEKDAY_LABELS = ['الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت', 'الأحد'];
const ar = (n) => String(n).replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[d]);
const fmtTime = (iso) => {
    if (!iso) return '—';
    const d = new Date(iso);
    return (
        d.toLocaleDateString('ar-SA', { month: 'short', day: 'numeric' }) +
        ' ' +
        d.toLocaleTimeString('ar-SA', { hour: '2-digit', minute: '2-digit' })
    );
};

axios.interceptors.response.use(
    (r) => r,
    (e) => {
        if ([401, 419].includes(e.response?.status)) router.visit('/login');
        return Promise.reject(e);
    },
);

const status = ref({});
const activeTab = ref('trainees');
const settings = reactive({
    reply_delay_minutes: 120,
    next_mission_gap_minutes: 15,
    work_start: 9,
    work_end: 17,
    weekend_days: '4,5',
    instant_mode: 0,
});
const trainees = ref([]);
const requests = ref([]);
const outbox = ref([]);
const reqBusy = ref(null);
const pendingRequests = computed(() => requests.value.filter((r) => r.status === 'pending').length);
const expanded = ref(null);
const confirmDelete = ref(null);
const attempts = ref([]);
const chrome = reactive({ email_header: '', email_footer: '', email_subject_prefix: '', email_signature: '' });
// محاكاة الكتالوج: تُقرأ لاختيار محاكاة المتدرب عند إضافته. تأليفها كله في
// صفحة /simulations المستقلة.
const simulations = ref([]);
const newTrainee = reactive({ name: '', email: '', simulation_id: 'builtin' });
const busy = reactive({ add: false, settings: false, chrome: false, mailbox: false });

// صناديق البريد: صناديق البيئة (تُعرض ولا تُحرَّر) وصناديق اللوحة معاً.
const mailboxes = ref([]);
const mailboxTransport = ref('smtp');
const mailbox = ref(null);
const testing = ref(null);
const blankMailbox = () => ({
    id: null, address: '', username: '', password: '',
    smtp_host: '', smtp_port: '', imap_host: '', imap_port: '', ews_endpoint: '',
    active: true,
});
const toast = reactive({ msg: '', error: false });

let toastTimer;
const showToast = (msg, error = false) => {
    toast.msg = msg;
    toast.error = error;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (toast.msg = ''), 4500);
};
const errMsg = (e) =>
    e.response?.data?.message ||
    Object.values(e.response?.data?.errors || {})[0]?.[0] ||
    'حدث خطأ';

async function loadStatus() {
    status.value = (await axios.get('/api/admin/status')).data;
}
const systemStatus = computed(() => {
    const checks = [
        { ok: status.value.agent_up, label: 'الـ Agent' },
        { ok: status.value.smtp_configured, label: 'SMTP' },
        { ok: status.value.imap_configured, label: 'IMAP' },
    ];
    const down = checks.filter((c) => !c.ok).map((c) => c.label);
    if (!down.length) return { ok: true, text: 'كل الأنظمة متصلة' };
    return { ok: false, text: `⚠️ غير متصل: ${down.join('، ')}` };
});
async function loadSettings() {
    Object.assign(settings, (await axios.get('/api/admin/settings')).data);
}
async function saveSettings() {
    busy.settings = true;
    try {
        await axios.put('/api/admin/settings', settings);
        showToast('حُفظت الإعدادات.');
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        busy.settings = false;
    }
}
async function loadSimulations() {
    try {
        simulations.value = (await axios.get('/api/admin/simulations')).data.items || [];
    } catch (e) {
        // الـ Agent غير متاح: تبقى القائمة فارغة ويُسند المتدرب للقضية المدمجة.
    }
}
/** نسبة التقدم من طول محاكاة المتدرب نفسه لا من ثابت. */
const progress = (t) => (t.mission_count ? (t.passed_count / t.mission_count) * 100 : 0);
const publishedSimulations = computed(() => simulations.value.filter((s) => s.state === 'published'));

// ----------------------------------------------------------- صناديق البريد

async function loadMailboxes() {
    try {
        const { data } = await axios.get('/api/admin/mailboxes');
        mailboxes.value = data.items || [];
        mailboxTransport.value = data.transport;
    } catch (e) {
        showToast(errMsg(e), true);
    }
}

function editMailbox(existing) {
    // كلمة المرور لا تُعاد من الخادم أبداً، فحقلها يبدأ فارغاً عند التعديل
    // ومعناه "اتركها كما هي".
    mailbox.value = existing
        ? { ...blankMailbox(), ...existing, password: '' }
        : blankMailbox();
}

async function saveMailbox() {
    busy.mailbox = true;
    try {
        const payload = { ...mailbox.value };
        const url = '/api/admin/mailboxes';

        payload.id
            ? await axios.put(`${url}/${payload.id}`, payload)
            : await axios.post(url, payload);

        showToast('حُفظ الصندوق.');
        mailbox.value = null;
        await loadMailboxes();
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        busy.mailbox = false;
    }
}

/** الفحص نداء متزامن قد يستغرق ثوانٍ: الصف يُعلَّم "جارٍ" حتى يعود جوابه. */
async function testMailbox(row) {
    testing.value = row.address;
    try {
        const { data } = row.id
            ? (await axios.post(`/api/admin/mailboxes/${row.id}/test`))
            : (await axios.post('/api/admin/mailboxes/test', { address: row.address }));

        const failed = Object.entries(data.checks)
            .filter(([, c]) => !c.ok)
            .map(([channel, c]) => `${channel.toUpperCase()}: ${c.error}`);

        showToast(data.ok ? `الصندوق ${row.address} يعمل.` : failed.join(' | '), !data.ok);
        await loadMailboxes();
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        testing.value = null;
    }
}

async function deleteMailbox(row) {
    try {
        await axios.delete(`/api/admin/mailboxes/${row.id}`);
        showToast('حُذف الصندوق.');
        await loadMailboxes();
    } catch (e) {
        showToast(errMsg(e), true);
    }
}

async function loadChrome() {
    Object.assign(chrome, (await axios.get('/api/admin/email-chrome')).data);
}
async function saveChrome() {
    busy.chrome = true;
    try {
        await axios.put('/api/admin/email-chrome', chrome);
        showToast('حُفظ مظهر البريد.');
        loadChrome();
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        busy.chrome = false;
    }
}
function weekendDaysArray() {
    return settings.weekend_days.split(',').map((s) => s.trim()).filter((s) => s !== '');
}
function isWeekendDay(i) {
    return weekendDaysArray().includes(String(i));
}
function toggleWeekendDay(i) {
    const days = weekendDaysArray();
    const pos = days.indexOf(String(i));
    if (pos >= 0) days.splice(pos, 1);
    else days.push(String(i));
    settings.weekend_days = days.sort((a, b) => a - b).join(',');
}
const scheduleSummary = computed(() => {
    const days = weekendDaysArray().map((i) => WEEKDAY_LABELS[+i]).filter(Boolean);
    const daysText = days.length ? `عدا يوم${days.length > 1 ? 'ي' : ''} ${days.join(' و')}` : 'كل أيام الأسبوع';
    return settings.instant_mode === 1
        ? 'الوضع الفوري مُفعّل حالياً — سترسل كل الرسائل مباشرةً دون انتظار.'
        : `سيصل رد الشخصية بعد ${ar(settings.reply_delay_minutes)} دقيقة من رد المتدرب، وتبدأ المهمة التالية بعد ${ar(settings.next_mission_gap_minutes)} دقيقة إضافية. يعمل الإرسال يومياً من الساعة ${ar(settings.work_start)}:٠٠ حتى الساعة ${ar(settings.work_end)}:٠٠، ${daysText}.`;
});
async function refresh() {
    try {
        const [t, o] = await Promise.all([
            axios.get('/api/admin/trainees'),
            axios.get('/api/admin/outbox'),
        ]);
        trainees.value = t.data;
        outbox.value = o.data;
        loadRequests();
        if (expanded.value) {
            attempts.value = (
                await axios.get(`/api/admin/trainees/${expanded.value}/attempts`)
            ).data.attempts;
        }
    } catch (e) {
        if (e.response?.status === 401 || e.response?.status === 419) {
            router.visit('/login');
        }
    }
}
async function addTrainee() {
    if (!newTrainee.name || !newTrainee.email) {
        showToast('أدخل الاسم والبريد.', true);
        return;
    }
    busy.add = true;
    try {
        await axios.post('/api/admin/trainees', newTrainee);
        newTrainee.name = '';
        newTrainee.email = '';
        newTrainee.simulation_id = 'builtin';
        showToast('سُجّل المتدرب وجُدول بريد المهمة الأولى.');
        refresh();
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        busy.add = false;
    }
}
async function loadRequests() {
    requests.value = (await axios.get('/api/admin/requests')).data;
}
async function approveRequest(r) {
    reqBusy.value = r.id;
    try {
        await axios.post(`/api/admin/requests/${r.id}/approve`);
        showToast('اعتُمد الطلب وأُرسلت المهمة الأولى.');
        await Promise.all([loadRequests(), refresh()]);
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        reqBusy.value = null;
    }
}
async function rejectRequest(r) {
    reqBusy.value = r.id;
    try {
        await axios.post(`/api/admin/requests/${r.id}/reject`);
        showToast('رُفض الطلب.');
        await loadRequests();
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        reqBusy.value = null;
    }
}
// مرجع مستقل لكل جدول: مشاركة مرجع واحد تُظهر "متأكد؟" على صفٍّ يحمل المعرّف
// نفسه في جدول آخر.
const confirmDeleteReq = ref(null);
async function removeRequest(r) {
    if (confirmDeleteReq.value !== r.id) {
        confirmDeleteReq.value = r.id;
        setTimeout(() => {
            if (confirmDeleteReq.value === r.id) confirmDeleteReq.value = null;
        }, 3500);
        return;
    }
    confirmDeleteReq.value = null;
    reqBusy.value = r.id;
    try {
        await axios.delete(`/api/admin/requests/${r.id}`);
        showToast('حُذف الطلب من السجل.');
        await loadRequests();
    } catch (e) {
        showToast(errMsg(e), true);
    } finally {
        reqBusy.value = null;
    }
}
const reviewedRequests = computed(() => requests.value.filter((r) => r.status !== 'pending').length);
const confirmClearReq = ref(false);
async function clearReviewedRequests() {
    if (!confirmClearReq.value) {
        confirmClearReq.value = true;
        setTimeout(() => (confirmClearReq.value = false), 3500);
        return;
    }
    confirmClearReq.value = false;
    try {
        const { data } = await axios.delete('/api/admin/requests');
        showToast(`حُذف ${data.deleted} من الطلبات المُراجَعة.`);
        await loadRequests();
    } catch (e) {
        showToast(errMsg(e), true);
    }
}
async function removeTrainee(t) {
    if (confirmDelete.value !== t.id) {
        confirmDelete.value = t.id;
        setTimeout(() => {
            if (confirmDelete.value === t.id) confirmDelete.value = null;
        }, 3500);
        return;
    }
    confirmDelete.value = null;
    try {
        await axios.delete(`/api/admin/trainees/${t.id}`);
        if (expanded.value === t.id) expanded.value = null;
        refresh();
        showToast('حُذف المتدرب وسجله بالكامل.');
    } catch (e) {
        showToast(errMsg(e), true);
    }
}
async function toggleDetail(t) {
    if (expanded.value === t.id) {
        expanded.value = null;
        return;
    }
    attempts.value = (
        await axios.get(`/api/admin/trainees/${t.id}/attempts`)
    ).data.attempts;
    expanded.value = t.id;
}
async function sendNow(o) {
    try {
        await axios.post(`/api/admin/outbox/${o.id}/send-now`);
        showToast('أُرسلت الرسالة الآن.');
        refresh();
    } catch (e) {
        showToast(errMsg(e), true);
    }
}
// مرجع مستقل عن confirmDelete الخاص بالمتدربين: مشاركته تعني أن تسليح زر حذف
// في جدول تُظهر "متأكد؟" على صف يحمل نفس المعرّف في الجدول الآخر.
const confirmDeleteMail = ref(null);
async function removeMail(o) {
    if (confirmDeleteMail.value !== o.id) {
        confirmDeleteMail.value = o.id;
        setTimeout(() => {
            if (confirmDeleteMail.value === o.id) confirmDeleteMail.value = null;
        }, 3500);
        return;
    }
    confirmDeleteMail.value = null;
    try {
        await axios.delete(`/api/admin/outbox/${o.id}`);
        showToast(o.sent_at ? 'حُذفت الرسالة من السجل.' : 'أُلغيت الرسالة المجدولة.');
        refresh();
    } catch (e) {
        showToast(errMsg(e), true);
    }
}
const confirmClearSent = ref(false);
async function clearSentMail() {
    if (!confirmClearSent.value) {
        confirmClearSent.value = true;
        setTimeout(() => (confirmClearSent.value = false), 3500);
        return;
    }
    confirmClearSent.value = false;
    try {
        const { data } = await axios.delete('/api/admin/outbox');
        showToast(`حُذف ${data.deleted} من الرسائل المرسَلة.`);
        refresh();
    } catch (e) {
        showToast(errMsg(e), true);
    }
}
function logout() {
    router.post('/logout');
}

let interval;
onMounted(() => {
    loadStatus();
    loadSettings();
    loadChrome();
    loadSimulations();
    // خارج دورة الـ 10 ثوانٍ عمداً: الصناديق تتغير بفعل المشرف وحده، وتحديثها
    // الدوري يعني استعلاماً بلا سبب كل عشر ثوانٍ طوال فتح اللوحة.
    loadMailboxes();
    refresh();
    interval = setInterval(refresh, 10000);
});
onUnmounted(() => clearInterval(interval));
</script>

<template>
    <Head title="لوحة التحكم" />

    <div class="wrap">
        <!-- header -->
        <div class="top">
            <img class="logo-mark" src="/images/logo-zco.jpeg" alt="الزمخشري ومشاركوه" />
            <div>
                <h1>لوحة تحكم المحاكاة القانونية</h1>
                <p>إدارة المتدربين — التدريب يتم بالكامل عبر البريد الإلكتروني</p>
            </div>
            <div class="spacer"></div>
            <span class="pill" :class="systemStatus.ok ? 'ok' : 'warn'" role="status">
                <span class="dot"></span> {{ systemStatus.text }}
            </span>
            <Link class="btn ghost" href="/simulations">المحاكاة</Link>
            <Link class="btn ghost" :href="route('profile.edit')">الملف الشخصي</Link>
            <button class="btn ghost" @click="logout">خروج</button>
        </div>

        <!-- التبويبات -->
        <div class="tabs" role="tablist">
            <button v-for="tb in TABS" :key="tb.id" type="button" role="tab"
                    class="tab" :class="{ on: activeTab === tb.id }"
                    :aria-selected="activeTab === tb.id"
                    @click="activeTab = tb.id">{{ tb.label
                    }}<span v-if="tb.id === 'requests' && pendingRequests" class="tab-count">{{ ar(pendingRequests) }}</span></button>
        </div>

        <div v-show="activeTab === 'trainees'" class="grid">
            <!-- المتدربون (البطاقة الرئيسية) -->
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>المتدربون</h2>
                    <span class="hint">{{ trainees.length ? ar(trainees.length) + ' متدرب' : '' }}</span></div>
                <div class="card-b" style="padding: 6px 10px 10px">
                    <table v-if="trainees.length">
                        <thead><tr>
                            <th>المتدرب</th><th class="hide-sm">البريد</th><th>التقدم</th>
                            <th>المهمة الحالية</th><th class="hide-sm">المحاكاة</th><th class="hide-sm">آخر نشاط</th><th><span class="sr-only">إجراءات</span></th>
                        </tr></thead>
                        <tbody>
                            <template v-for="t in trainees" :key="t.id">
                                <tr class="expandable" role="button" tabindex="0"
                                    :aria-expanded="expanded === t.id"
                                    :aria-label="`عرض تفاصيل المتدرب ${t.name}`"
                                    @click="toggleDetail(t)"
                                    @keydown.enter.prevent="toggleDetail(t)"
                                    @keydown.space.prevent="toggleDetail(t)">
                                    <td><span class="chev" aria-hidden="true">▸</span> <b class="name-cell">{{ t.name }}</b></td>
                                    <td class="hide-sm muted">{{ t.email }}</td>
                                    <td>
                                        <span class="mini-track"><span class="mini-fill" :style="{ width: progress(t) + '%' }"></span></span>
                                        <span class="muted"> {{ ar(t.passed_count) }}/{{ ar(t.mission_count || '؟') }}</span>
                                    </td>
                                    <td>
                                        <span v-if="t.completed" class="badge done">أكمل المحاكاة</span>
                                        <template v-else>المهمة {{ ar(t.current_mission) }}</template>
                                    </td>
                                    <td class="hide-sm muted name-cell">{{ t.simulation_name }}</td>
                                    <td class="hide-sm muted">{{ fmtTime(t.last_attempt_at) }}</td>
                                    <td class="cell-end">
                                        <button class="btn danger" :class="{ arm: confirmDelete === t.id }"
                                                :aria-label="confirmDelete === t.id ? `تأكيد حذف المتدرب ${t.name}` : `حذف المتدرب ${t.name}`"
                                                @click.stop="removeTrainee(t)"
                                                @keydown.enter.stop @keydown.space.stop>
                                            {{ confirmDelete === t.id ? 'متأكد؟ اضغط للتأكيد' : 'حذف' }}
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="expanded === t.id" class="detail-row">
                                    <td colspan="7">
                                        <div v-if="!attempts.length" class="empty">لا توجد ردود من هذا المتدرب بعد.</div>
                                        <div v-for="a in attempts" :key="a.id" class="attempt">
                                            <div class="attempt-h">
                                                <b>المهمة {{ ar(a.mission_id) }}</b>
                                                <span class="badge" :class="a.status">{{ STATUS_AR[a.status] }} — {{ ar(a.score) }}</span>
                                                <span
                                                    v-if="a.injection_flagged"
                                                    class="badge flagged"
                                                    title="احتوى هذا الرد على محاولة لتوجيه المقيّم. تم تقييم الرد على أساس محتواه الفعلي، ولم تؤثر المحاولة على الدرجة."
                                                >محاولة تلاعب</span>
                                                <span class="t">{{ fmtTime(a.created_at) }}</span>
                                            </div>
                                            <div class="comps">
                                                <span v-for="(v, k) in a.competencies" :key="k">{{ COMP_AR[k] }}: <b>{{ ar(v) }}</b></span>
                                            </div>
                                            <div class="trainee-body">{{ a.body }}</div>
                                            <ul v-if="a.feedback?.length" class="fb">
                                                <li v-for="(f, i) in a.feedback" :key="i">{{ f }}</li>
                                            </ul>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <div v-else class="empty">لا يوجد متدربون بعد — سجّل أول متدرب من بطاقة التسجيل بالأسفل.</div>
                </div>
            </div>

            <!-- تسجيل متدرب -->
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>تسجيل متدرب جديد</h2>
                    <span class="hint">يُرسَل له بريد المهمة الأولى تلقائياً</span></div>
                <div class="card-b">
                    <div class="frow">
                        <div><label>الاسم</label><input v-model="newTrainee.name" placeholder="مثال: سارة الأحمد" /></div>
                        <div><label>البريد الإلكتروني</label><input v-model="newTrainee.email" type="email" placeholder="trainee@example.com" /></div>
                        <div><label>المحاكاة</label>
                            <select v-model="newTrainee.simulation_id">
                                <option v-for="s in publishedSimulations" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                    </div>
                    <button class="btn" :disabled="busy.add" :aria-busy="busy.add" @click="addTrainee">{{ busy.add ? 'جارٍ التسجيل…' : 'تسجيل وإرسال المهمة الأولى' }}</button>
                </div>
            </div>
        </div>

        <div v-show="activeTab === 'requests'" class="grid">
            <!-- طلبات الانضمام -->
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>طلبات الانضمام</h2>
                    <span class="hint">{{ pendingRequests ? ar(pendingRequests) + ' قيد المراجعة' : 'من الصفحة الرئيسية' }}</span>
                    <button v-if="reviewedRequests" class="btn danger" :class="{ arm: confirmClearReq }"
                            :aria-label="confirmClearReq ? 'تأكيد حذف كل الطلبات المُراجَعة' : 'حذف الطلبات المُراجَعة من السجل'"
                            @click="clearReviewedRequests()">
                        {{ confirmClearReq ? 'متأكد؟ اضغط للتأكيد' : 'حذف المُراجَع' }}
                    </button>
                </div>
                <div class="card-b" style="padding: 6px 10px 10px">
                    <table v-if="requests.length">
                        <thead><tr>
                            <th>البريد</th><th>الحالة</th>
                            <th class="hide-sm">تاريخ الطلب</th><th><span class="sr-only">إجراءات</span></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="r in requests" :key="r.id">
                                <td class="name-cell"><b>{{ r.email }}</b></td>
                                <td><span class="badge" :class="r.status">{{ REQ_STATUS_AR[r.status] }}</span></td>
                                <td class="hide-sm muted">{{ fmtTime(r.created_at) }}</td>
                                <td class="cell-end">
                                    <template v-if="r.status === 'pending'">
                                        <button class="btn now" :disabled="reqBusy === r.id"
                                                :aria-label="`اعتماد طلب ${r.email}`"
                                                @click="approveRequest(r)">اعتماد</button>
                                        <button class="btn danger" :disabled="reqBusy === r.id"
                                                :aria-label="`رفض طلب ${r.email}`"
                                                @click="rejectRequest(r)">رفض</button>
                                    </template>
                                    <span v-else class="muted">{{ fmtTime(r.reviewed_at) }}</span>
                                    <button class="btn danger" :class="{ arm: confirmDeleteReq === r.id }"
                                            :disabled="reqBusy === r.id"
                                            :aria-label="confirmDeleteReq === r.id
                                                ? `تأكيد حذف طلب ${r.email}`
                                                : `حذف طلب ${r.email} من السجل`"
                                            @click="removeRequest(r)">
                                        {{ confirmDeleteReq === r.id ? 'متأكد؟' : 'حذف' }}
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <div v-else class="empty">لا توجد طلبات بعد — تصل الطلبات من الصفحة الرئيسية للموقع.</div>
                </div>
            </div>
        </div>

        <div v-show="activeTab === 'settings'" class="grid">
            <!-- إعدادات -->
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>إعدادات الجدولة</h2>
                    <span class="hint">متى تصل الردود للمتدربين</span></div>
                <div class="card-b">
                    <div class="frow">
                        <div>
                            <label>تأخير رد الشخصية</label>
                            <input v-model.number="settings.reply_delay_minutes" type="number" min="0" />
                            <span class="field-hint">دقائق الانتظار قبل إرسال رد الشخصية بعد رد المتدرب</span>
                        </div>
                        <div>
                            <label>فاصل المهمة التالية</label>
                            <input v-model.number="settings.next_mission_gap_minutes" type="number" min="0" />
                            <span class="field-hint">دقائق إضافية قبل إرسال بريد المهمة التي تليها</span>
                        </div>
                    </div>
                    <div class="frow">
                        <div>
                            <label>بداية الدوام</label>
                            <input v-model.number="settings.work_start" type="number" min="0" max="23" />
                            <span class="field-hint">من ٠ إلى ٢٣ — مثال: ٩ تعني الساعة التاسعة صباحاً</span>
                        </div>
                        <div>
                            <label>نهاية الدوام</label>
                            <input v-model.number="settings.work_end" type="number" min="1" max="24" />
                            <span class="field-hint">من ١ إلى ٢٤ — مثال: ١٧ تعني الساعة الخامسة مساءً</span>
                        </div>
                    </div>
                    <div class="fgroup">
                        <label id="weekend-label">أيام الإجازة</label>
                        <div class="day-picker" role="group" aria-labelledby="weekend-label">
                            <button v-for="(d, i) in WEEKDAY_LABELS" :key="i" type="button"
                                    class="day-btn" :class="{ on: isWeekendDay(i) }"
                                    :aria-pressed="isWeekendDay(i)"
                                    @click="toggleWeekendDay(i)">{{ d }}</button>
                        </div>
                    </div>
                    <div class="instant-box" :class="{ on: settings.instant_mode === 1 }"
                         role="switch" tabindex="0"
                         :aria-checked="settings.instant_mode === 1"
                         aria-label="الوضع الفوري — إرسال كل الرسائل فوراً"
                         @click="settings.instant_mode = settings.instant_mode === 1 ? 0 : 1"
                         @keydown.enter.prevent="settings.instant_mode = settings.instant_mode === 1 ? 0 : 1"
                         @keydown.space.prevent="settings.instant_mode = settings.instant_mode === 1 ? 0 : 1">
                        <div class="instant-txt">
                            <b>⚡ الوضع الفوري <span class="tag-test">للاختبار</span></b>
                            <span>يتجاهل التأخيرات وساعات العمل — كل الرسائل تُرسل فوراً</span>
                        </div>
                        <div class="toggle" :class="{ on: settings.instant_mode === 1 }" aria-hidden="true"><span class="knob"></span></div>
                    </div>
                    <div class="schedule-summary">🕐 {{ scheduleSummary }}</div>
                    <button class="btn ghost" :disabled="busy.settings" :aria-busy="busy.settings" @click="saveSettings">{{ busy.settings ? 'جارٍ الحفظ…' : 'حفظ الإعدادات' }}</button>
                </div>
            </div>
        </div>

        <div v-show="activeTab === 'outbox'" class="grid">
            <!-- البريد -->
            <div class="card full">
                <div class="card-h">
                    <span class="cd"></span><h2>قائمة البريد</h2><span class="hint">المجدول والمرسل</span>
                    <button v-if="outbox.some((o) => o.sent_at)" class="btn danger"
                            :class="{ arm: confirmClearSent }"
                            :aria-label="confirmClearSent ? 'تأكيد حذف كل الرسائل المرسَلة' : 'حذف الرسائل المرسَلة من السجل'"
                            @click="clearSentMail()">
                        {{ confirmClearSent ? 'متأكد؟ اضغط للتأكيد' : 'حذف المرسَل' }}
                    </button>
                </div>
                <div class="card-b" style="max-height: 420px; overflow-y: auto">
                    <div v-if="!outbox.length" class="empty">لا توجد رسائل بعد.</div>
                    <div v-for="o in outbox" :key="o.id" class="mail-row">
                        <div class="mail-ic" :class="o.sent_at ? 'sent' : 'pending'">{{ o.sent_at ? '✉️' : '⏳' }}</div>
                        <div class="mail-info">
                            <div class="s">{{ o.subject }}</div>
                            <div class="m">
                                {{ o.from_name }} ← {{ o.trainee_name }} · {{ KIND_AR[o.kind] || o.kind }}
                                <b v-if="o.delivery === 'dry-run'"> · تجريبي</b>
                            </div>
                        </div>
                        <div class="mail-when">
                            <template v-if="!o.sent_at">
                                <b>{{ fmtTime(o.send_after) }}</b><br />
                                <button class="btn now" @click="sendNow(o)">أرسل الآن</button>
                            </template>
                            <template v-else>أُرسل<br />{{ fmtTime(o.sent_at) }}</template>
                            <button class="btn danger" :class="{ arm: confirmDeleteMail === o.id }"
                                    :aria-label="confirmDeleteMail === o.id
                                        ? `تأكيد حذف الرسالة ${o.subject}`
                                        : (o.sent_at ? `حذف الرسالة ${o.subject} من السجل` : `إلغاء إرسال ${o.subject}`)"
                                    @click="removeMail(o)">
                                {{ confirmDeleteMail === o.id ? 'متأكد؟' : (o.sent_at ? 'حذف' : 'إلغاء') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============================================ صناديق البريد -->
        <div v-show="activeTab === 'mailboxes'" class="grid">
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>صناديق البريد</h2>
                    <span class="hint">
                        كل شخصية ترسل وتستقبل من صندوقها. النقل الفعّال:
                        {{ mailboxTransport === 'ews' ? 'EWS (منفذ ٤٤٣)' : 'SMTP/IMAP' }}
                    </span>
                </div>
                <div class="card-b">
                    <div class="table-wrap" v-if="mailboxes.length">
                    <table>
                        <thead><tr>
                            <th>العنوان</th><th class="hide-sm">المصدر</th>
                            <th>آخر فحص</th><th>الحالة</th><th></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="m in mailboxes" :key="m.address">
                                <td>
                                    {{ m.address }}
                                    <span v-if="!m.active" class="badge draft">معطَّل</span>
                                </td>
                                <td class="hide-sm">
                                    <span class="badge soft">{{ m.source === 'db' ? 'اللوحة' : 'البيئة' }}</span>
                                </td>
                                <td>{{ m.last_checked_at ? fmtTime(m.last_checked_at) : '—' }}</td>
                                <td>
                                    <span v-if="m.last_check_ok === true" class="badge published">يعمل</span>
                                    <span v-else-if="m.last_check_ok === false" class="badge draft"
                                          :title="m.last_check_error">لا يعمل</span>
                                    <span v-else class="hint">لم يُفحص</span>
                                </td>
                                <td>
                                    <button class="btn now" :disabled="testing === m.address"
                                            @click="testMailbox(m)">
                                        {{ testing === m.address ? 'جارٍ الفحص…' : 'فحص' }}
                                    </button>
                                    <template v-if="m.source === 'db'">
                                        <button class="btn now" @click="editMailbox(m)">تعديل</button>
                                        <button class="btn danger" @click="deleteMailbox(m)">حذف</button>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <p v-else class="empty">لا صناديق بعد.</p>

                    <button v-if="!mailbox" class="btn" @click="editMailbox(null)">إضافة صندوق</button>

                    <!-- محرر الصندوق -->
                    <div v-if="mailbox" class="editor">
                        <h3>{{ mailbox.id ? 'تعديل الصندوق' : 'صندوق جديد' }}</h3>

                        <div class="frow">
                            <div class="fgroup"><label>عنوان البريد</label>
                                <input v-model="mailbox.address" placeholder="sara@zamakhchary.com" /></div>
                            <div class="fgroup"><label>كلمة المرور</label>
                                <input v-model="mailbox.password" type="password"
                                       :placeholder="mailbox.id ? 'اتركها فارغة لإبقائها كما هي' : ''" /></div>
                        </div>

                        <div class="frow">
                            <div class="fgroup"><label>اسم الدخول (اختياري)</label>
                                <input v-model="mailbox.username" placeholder="نفس العنوان إن تُرك فارغاً" /></div>
                            <div class="fgroup"><label>مفعَّل</label>
                                <label class="inline">
                                    <input v-model="mailbox.active" type="checkbox" /> يُرسَل منه ويُستقصى
                                </label>
                            </div>
                        </div>

                        <p class="field-hint">
                            المضيفات اختيارية — الفارغ يرث إعداد الخادم. لا تملأها إلا إذا كان هذا
                            الصندوق على خادم مختلف.
                        </p>

                        <div class="frow" v-if="mailboxTransport !== 'ews'">
                            <div class="fgroup"><label>مضيف SMTP</label><input v-model="mailbox.smtp_host" /></div>
                            <div class="fgroup narrow"><label>منفذ</label>
                                <input v-model="mailbox.smtp_port" type="number" /></div>
                            <div class="fgroup"><label>مضيف IMAP</label><input v-model="mailbox.imap_host" /></div>
                            <div class="fgroup narrow"><label>منفذ</label>
                                <input v-model="mailbox.imap_port" type="number" /></div>
                        </div>
                        <div class="fgroup" v-else>
                            <label>نقطة نهاية EWS</label>
                            <input v-model="mailbox.ews_endpoint" placeholder="https://mail.example.com/EWS/Exchange.asmx" />
                        </div>

                        <div class="frow">
                            <button class="btn" :disabled="busy.mailbox" @click="saveMailbox">حفظ</button>
                            <button class="btn ghost" @click="mailbox = null">إلغاء</button>
                            <span class="field-hint">بعد الحفظ، افحص الصندوق قبل ربط شخصية به.</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div v-show="activeTab === 'chrome'" class="grid">
            <!-- مظهر البريد -->
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>مظهر البريد</h2>
                    <span class="hint">ترويسة وتذييل وتوقيع كل الرسائل</span></div>
                <div class="card-b">
                    <div class="fgroup">
                        <label>الترويسة (أعلى الرسالة)</label>
                        <textarea v-model="chrome.email_header" rows="2"></textarea>
                        <span class="field-hint">السطر الأول اسم المكتب (بخط عريض) وما بعده الوصف. إذا تُرك فارغاً يُستخدم النص الافتراضي.</span>
                    </div>
                    <div class="fgroup">
                        <label>التذييل (أسفل الرسالة)</label>
                        <textarea v-model="chrome.email_footer" rows="3"></textarea>
                        <span class="field-hint">إذا تُرك فارغاً يُستخدم النص الافتراضي.</span>
                    </div>
                    <div class="fgroup">
                        <label>التوقيع المؤسسي</label>
                        <textarea v-model="chrome.email_signature" rows="3"></textarea>
                        <span class="field-hint">يظهر في منطقة التذييل إضافةً إلى توقيع الشخصية داخل نص الرسالة. اتركه فارغاً لإخفائه.</span>
                    </div>
                    <div class="fgroup">
                        <label>بادئة الموضوع</label>
                        <input v-model="chrome.email_subject_prefix" placeholder="مثال: [برنامج التدريب]" />
                        <span class="field-hint">تُضاف إلى بداية موضوع كل رسالة مرة واحدة. اتركها فارغة لتعطيلها.</span>
                    </div>
                    <button class="btn ghost" :disabled="busy.chrome" :aria-busy="busy.chrome" @click="saveChrome">{{ busy.chrome ? 'جارٍ الحفظ…' : 'حفظ مظهر البريد' }}</button>
                </div>
            </div>

        </div>
    </div>

    <div id="toast" :class="{ show: toast.msg, error: toast.error }">{{ toast.msg }}</div>
</template>

<style scoped>
/* Shared design-system primitives (.wrap/.top/.card/.btn/.frow/.badge/.pill/…) now
   live globally in resources/css/app.css, namespaced under .wrap. This block keeps
   ONLY dashboard-specific classes (scheduling controls, trainees table, mail rows). */
.day-picker{display:flex;flex-wrap:wrap;gap:6px}
.fgroup textarea{width:100%;font:inherit;color:var(--ink);background:#fff;border:1.5px solid var(--line);
  border-radius:9px;padding:8px 11px;line-height:1.9;resize:vertical;transition:border-color .15s}
.fgroup textarea:focus{outline:none;border-color:var(--mint)}
.day-btn{flex:1 1 auto;min-width:58px;cursor:pointer;font-size:12px;font-weight:700;color:var(--ink-soft);
  background:var(--milky);border:1.5px solid var(--line);border-radius:9px;padding:7px 6px;transition:.15s}
.day-btn:hover{border-color:var(--mint-line)}
.day-btn.on{background:var(--mint);border-color:var(--mint);color:#fff}
.day-btn[aria-pressed=true]{background:var(--mint);border-color:var(--mint);color:#fff}
.schedule-summary{font-size:12px;color:var(--ink-soft);background:var(--mint-tint);border:1px solid var(--mint-line);
  border-radius:10px;padding:9px 12px;margin-bottom:14px;line-height:1.7}
.instant-box{display:flex;align-items:center;gap:12px;cursor:pointer;user-select:none;
  background:var(--milky);border:1.5px solid var(--line);border-radius:12px;
  padding:10px 14px;margin:2px 0 14px;transition:border-color .2s,background .2s}
.instant-box:hover{border-color:var(--mint-line)}
.instant-box.on{background:var(--mint-tint);border-color:var(--mint)}
.instant-txt{flex:1;display:flex;flex-direction:column;line-height:1.6}
.instant-txt b{font-size:13px;color:var(--ink)}
.instant-txt span{font-size:11.5px;color:var(--ink-faint)}
.tag-test{font-size:10px;font-weight:700;color:#8a6414;background:rgba(223,163,43,.15);border-radius:12px;padding:1px 8px;margin-inline-start:4px}
.toggle{width:44px;height:24px;flex:none;border-radius:14px;background:rgba(30,32,68,.18);position:relative;transition:background .25s;padding:0;border:0}
.toggle .knob{position:absolute;top:3px;inset-inline-start:3px;width:18px;height:18px;border-radius:50%;background:#fff;
  box-shadow:0 1px 4px rgba(30,32,68,.3);transition:transform .25s cubic-bezier(.22,1,.36,1)}
.toggle.on{background:var(--mint)}
.toggle.on .knob{transform:translateX(-20px)}
.attempt{background:#fff;border:1px solid var(--line-soft);border-radius:12px;padding:12px 15px;margin-bottom:10px}
.attempt-h{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:5px}
.attempt-h b{font-size:13px}
.badge.flagged{background:#FDF0E6;color:#B4541F;border:1px solid #E9C4A8;cursor:help}
.attempt-h .t{font-size:11px;color:var(--ink-faint)}
.comps{display:flex;gap:14px;flex-wrap:wrap;font-size:11.5px;color:var(--ink-soft);margin:4px 0}
.comps b{color:var(--ink)}
.fb{font-size:12px;color:var(--ink-soft);margin-top:4px;list-style:disc;padding-inline-start:18px}
.trainee-body{font-size:12px;color:var(--ink-soft);background:var(--milky);border-radius:8px;padding:8px 12px;margin:6px 0;white-space:pre-wrap;max-height:120px;overflow-y:auto}
.mail-row{display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid var(--line-soft)}
.mail-row:last-child{border-bottom:0}
.mail-ic{width:34px;height:34px;flex:none;border-radius:10px;display:grid;place-items:center;font-size:15px}
.mail-ic.pending{background:rgba(223,163,43,.13)}
.mail-ic.sent{background:var(--mint-tint)}
.mail-info{flex:1;min-width:0}
.mail-info .s{font-size:13px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mail-info .m{font-size:11.5px;color:var(--ink-faint)}
.mail-when{font-size:11.5px;color:var(--ink-soft);text-align:end;flex:none}
.mail-when b{color:var(--mint-deep)}
/* نقطة الهاتف كلها في app.css الآن (‎.hide-sm‎/‎.name-cell‎/حشوة الخلايا): كانت
   هنا 640px وهناك 720px، فتختفي الأعمدة على عرضٍ ويبقى الجدول مكدّساً على آخر. */
</style>
