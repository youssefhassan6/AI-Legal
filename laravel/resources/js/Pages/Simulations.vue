<script setup>
/**
 * تأليف المحاكاة.
 *
 * صفحة مستقلة عن Dashboard.vue عمداً: الكتالوج والطاقم والمستندات ومحرر المهمة
 * (خمسة عشر حقلاً وثلاث كتل تفريع) كانت ستضاعف حجم ملفٍ من 700 سطر.
 *
 * `revision` يدور مع كل حفظ: يخرج مع الطلب ويعود في الرد. حفظٌ على نسخة قديمة
 * يُرفض بـ 409 بدل أن يمحو عمل مشرف آخر بصمت.
 */
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onMounted, reactive, ref } from 'vue';

const COMP_AR = {
    legal_analysis: 'تحليل قانوني',
    communication: 'تواصل',
    client_management: 'إدارة عميل',
    professionalism: 'منهجية',
};
const COMP_KEYS = Object.keys(COMP_AR);
const STATUS_AR = { excellent: 'ممتاز', average: 'متوسط', poor: 'ضعيف' };
const STATE_AR = { draft: 'مسودة', published: 'منشورة' };

/**
 * حقول القضية الكاملة. تُعرَّف كجداول لا كقالب مكرر: سبعة عشر حقلاً مكتوبة
 * يدوياً في القالب تعني سبعة عشر موضعاً يجب تعديلها كلما أُضيف حقل واحد.
 */
const CASE_TEXTS = [
    ['summary', 'ملخص القضية الكامل', 'الوقائع والمطالبة والموقف الحقيقي — هذا هو الحد الأدنى المطلوب للنشر', 6],
    ['background', 'الخلفية', 'كيف نشأ النزاع وعلاقة الأطراف قبله', 4],
    ['legal_analysis', 'التحليل القانوني الكامل', 'ما هو صحيح قانوناً في هذه القضية، ولماذا', 6],
    ['correct_position', 'الموقف القانوني الصحيح المتوقع', 'الخلاصة التي يُفترض أن يصل إليها متدرب كفء', 4],
    ['strategy', 'الاستراتيجية المثلى', 'ترتيب الخطوات الصحيح للتعامل مع القضية', 4],
    ['expected_resolution', 'الحل/النتيجة المتوقعة', 'كيف تنتهي القضية على الأرجح', 3],
];

const CASE_LISTS = [
    ['legal_issues', 'المسائل القانونية المثارة'],
    ['applicable_laws', 'الأنظمة واللوائح ذات الصلة'],
    ['key_clauses', 'البنود التعاقدية الجوهرية'],
    ['evidence', 'الأدلة والمستندات ودلالتها'],
    ['claims', 'المطالبات الممكنة'],
    ['defenses', 'الدفوع الممكنة'],
    ['risks', 'المخاطر'],
    ['common_mistakes', 'أخطاء شائعة يقع فيها المتدربون'],
];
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

const list = ref([]);
const current = ref(null);
const mailboxes = ref([]);
const busy = reactive({ list: false, save: false });
const toast = reactive({ msg: '', error: false });
const newSim = reactive({ name: '', description: '' });
const confirmDelete = ref(null);
// القضية الكاملة أولاً: هي ما تُبنى عليه المهام، وفتح المحرر على "المهام"
// يدعو إلى تأليف مهامٍ لقضية لم تُكتب حقيقتها بعد.
const editorTab = ref('case');

const blankMission = () => ({
    id: null,
    day: 1,
    character: '',
    title: '',
    subject: '',
    body: '',
    attachments: [],
    goal: '',
    revealed_facts: [],
    expected_behaviors: [''],
    critical_mistakes: [''],
    evaluation: [''],
    weights: { legal_analysis: 25, communication: 25, client_management: 25, professionalism: 25 },
    branching: {
        excellent: { reply_guidance: '', next_action: '' },
        average: { reply_guidance: '', next_action: '' },
        poor: { reply_guidance: '', next_action: '' },
    },
});

const mission = ref(null);
const character = ref(null);
const document_ = ref(null);
const caseForm = ref(null);

/** نسخة قابلة للتحرير من القضية الكاملة، بصف فارغ في ذيل كل قائمة للإضافة. */
function loadCaseForm() {
    const stored = JSON.parse(JSON.stringify(current.value?.full_case || {}));

    caseForm.value = {
        ...Object.fromEntries(CASE_TEXTS.map(([key]) => [key, stored[key] || ''])),
        ...Object.fromEntries(CASE_LISTS.map(([key]) => [key, [...(stored[key] || []), '']])),
        parties: [...(stored.parties || []), { key: '', name: '', role: '', description: '' }],
        timeline: [...(stored.timeline || []), { date: '', event: '' }],
        facts: [...(stored.facts || []), { id: '', text: '', hidden: false }],
    };
}

const visibleFacts = computed(() =>
    (current.value?.full_case?.facts || []).filter((f) => !f.hidden),
);

const readOnly = computed(() => !!current.value?.builtin);
const weightTotal = computed(() =>
    mission.value ? COMP_KEYS.reduce((sum, k) => sum + Number(mission.value.weights[k] || 0), 0) : 0,
);
const gapsFor = (missionId) =>
    (current.value?.validation?.gaps || []).filter((g) => g.mission_id === missionId);
const globalGaps = computed(() =>
    (current.value?.validation?.gaps || []).filter((g) => g.mission_id === null),
);

function say(msg, error = false) {
    toast.msg = msg;
    toast.error = error;
    setTimeout(() => (toast.msg = ''), 3200);
}

/** رسالة الخطأ كما جاءت من الخادم — عربية جاهزة للعرض في كل مسارات التأليف. */
function fail(e, fallback) {
    const data = e.response?.data || {};
    const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
    say(first || data.message || fallback, true);

    if (e.response?.status === 409) {
        // نسخة قديمة: إعادة الفتح هي التصرف الوحيد الصحيح.
        open(current.value.id);
    }
}

async function load() {
    busy.list = true;
    try {
        list.value = (await axios.get('/api/admin/simulations')).data.items || [];
    } catch (e) {
        fail(e, 'تعذّر تحميل المحاكاة.');
    } finally {
        busy.list = false;
    }
}

async function open(id) {
    try {
        current.value = (await axios.get(`/api/admin/simulations/${id}`)).data;
        mission.value = null;
        character.value = null;
        document_.value = null;
        loadCaseForm();

        if (!current.value.builtin) {
            mailboxes.value = (
                await axios.get(`/api/admin/simulations/${id}/mailboxes`)
            ).data.items || [];
        }
    } catch (e) {
        fail(e, 'تعذّر فتح المحاكاة.');
    }
}

function close() {
    current.value = null;
    load();
}

/** كل كتابة تحمل رقم النسخة التي فُتح عليها المحرر. */
const withRevision = (payload = {}) => ({ ...payload, revision: current.value?.revision });

async function write(fn, okMessage) {
    busy.save = true;
    try {
        const { data } = await fn();
        say(okMessage);
        await open(data.id || current.value.id);
        return true;
    } catch (e) {
        fail(e, 'تعذّر الحفظ.');
        return false;
    } finally {
        busy.save = false;
    }
}

async function createSim() {
    if (!newSim.name.trim()) return say('اسم المحاكاة مطلوب.', true);

    busy.save = true;
    try {
        const { data } = await axios.post('/api/admin/simulations', { ...newSim });
        newSim.name = '';
        newSim.description = '';
        say('أُنشئت المسودة.');
        await open(data.id);
    } catch (e) {
        fail(e, 'تعذّر إنشاء المحاكاة.');
    } finally {
        busy.save = false;
    }
}

async function duplicate(sim) {
    const name = window.prompt('اسم النسخة الجديدة:', `${sim.name} (نسخة)`);
    if (!name) return;

    busy.save = true;
    try {
        const { data } = await axios.post(`/api/admin/simulations/${sim.id}/duplicate`, { name });
        say('أُنشئت النسخة.');
        await open(data.id);
    } catch (e) {
        fail(e, 'تعذّر النسخ.');
    } finally {
        busy.save = false;
    }
}

async function destroySim(sim) {
    try {
        await axios.delete(`/api/admin/simulations/${sim.id}`);
        confirmDelete.value = null;
        say('حُذفت المحاكاة.');
        await load();
    } catch (e) {
        confirmDelete.value = null;
        fail(e, 'تعذّر الحذف.');
    }
}

const publish = () =>
    write(
        () => axios.post(`/api/admin/simulations/${current.value.id}/publish`, withRevision()),
        'نُشرت المحاكاة.',
    );

const unpublish = () =>
    write(
        () => axios.post(`/api/admin/simulations/${current.value.id}/unpublish`, withRevision()),
        'أُلغي نشر المحاكاة.',
    );

const saveMeta = () =>
    write(
        () =>
            axios.put(
                `/api/admin/simulations/${current.value.id}`,
                withRevision({ name: current.value.name, description: current.value.description }),
            ),
        'حُفظت البيانات.',
    );

// ---------------------------------------------------------- القضية الكاملة

/**
 * تُحفظ ككتلة واحدة، والصفوف الفارغة تُسقط قبل الإرسال — الصف الفارغ في ذيل
 * كل قائمة أداةُ إدخال لا محتوى، وإرساله يعني واقعةً بلا نص ترفضها الخادم.
 */
function saveFullCase() {
    const form = caseForm.value;
    const payload = Object.fromEntries(CASE_TEXTS.map(([key]) => [key, form[key]]));

    CASE_LISTS.forEach(([key]) => {
        payload[key] = form[key].filter((line) => line.trim());
    });

    payload.parties = form.parties
        .filter((p) => p.name.trim())
        .map((p) => ({ key: p.key || '', name: p.name, role: p.role || '', description: p.description || '' }));

    payload.timeline = form.timeline
        .filter((t) => t.event.trim())
        .map((t) => ({ date: t.date || '', event: t.event }));

    payload.facts = form.facts
        .filter((f) => f.id.trim() && f.text.trim())
        .map((f) => ({ id: f.id.trim(), text: f.text, hidden: !!f.hidden }));

    return write(
        () => axios.put(`/api/admin/simulations/${current.value.id}/full-case`, withRevision(payload)),
        'حُفظت القضية الكاملة.',
    );
}

function growObjects(rows, blank) {
    const last = rows[rows.length - 1];
    if (Object.values(last).some((v) => typeof v === 'string' && v.trim())) rows.push({ ...blank });
}

// ------------------------------------------------------------------ الطاقم

function editCharacter(existing) {
    character.value = existing
        ? { ...existing, personality: [...(existing.personality || []), ''] }
        : { key: '', name: '', role: '', signature: '', mailbox: '', personality: [''], isNew: true };
}

function saveCharacter() {
    const payload = {
        ...character.value,
        personality: character.value.personality.filter((p) => p.trim()),
    };
    delete payload.isNew;

    const url = `/api/admin/simulations/${current.value.id}/characters`;

    return write(
        () =>
            character.value.isNew
                ? axios.post(url, withRevision(payload))
                : axios.put(`${url}/${character.value.key}`, withRevision(payload)),
        'حُفظت الشخصية.',
    ).then((ok) => ok && (character.value = null));
}

const deleteCharacter = (key) =>
    write(
        () => axios.delete(`/api/admin/simulations/${current.value.id}/characters/${key}`),
        'حُذفت الشخصية.',
    );

// ---------------------------------------------------------------- المستندات

function editDocument(existing) {
    document_.value = existing
        ? { significance: '', ...existing }
        : { id: '', title: '', content: '', significance: '', isNew: true };
}

function saveDocument() {
    const payload = { ...document_.value };
    delete payload.isNew;

    const url = `/api/admin/simulations/${current.value.id}/documents`;

    return write(
        () =>
            document_.value.isNew
                ? axios.post(url, withRevision(payload))
                : axios.put(`${url}/${document_.value.id}`, withRevision({
                      title: payload.title,
                      content: payload.content,
                      significance: payload.significance || '',
                  })),
        'حُفظ المستند.',
    ).then((ok) => ok && (document_.value = null));
}

const deleteDocument = (id) =>
    write(
        () => axios.delete(`/api/admin/simulations/${current.value.id}/documents/${id}`),
        'حُذف المستند.',
    );

// ------------------------------------------------------------------- المهام

function editMission(existing) {
    if (!existing) {
        mission.value = blankMission();
        return;
    }

    // الأوزان تُعرض نسباً مئوية وتُخزَّن كسوراً: المشرف يفكر بـ35% لا بـ0.35.
    mission.value = {
        ...JSON.parse(JSON.stringify(existing)),
        subject: existing.email.subject,
        body: existing.email.body,
        attachments: [...(existing.email.attachments || [])],
        revealed_facts: [...(existing.revealed_facts || [])],
        expected_behaviors: [...(existing.expected_behaviors || []), ''],
        critical_mistakes: [...(existing.critical_mistakes || []), ''],
        evaluation: [...(existing.evaluation || []), ''],
        weights: COMP_KEYS.reduce(
            (acc, k) => ({ ...acc, [k]: Math.round((existing.weights?.[k] ?? 0) * 100) }),
            {},
        ),
        branching: ['excellent', 'average', 'poor'].reduce(
            (acc, s) => ({
                ...acc,
                [s]: {
                    reply_guidance: existing.branching?.[s]?.reply_guidance || '',
                    next_action: existing.branching?.[s]?.next_action || '',
                },
            }),
            {},
        ),
    };
}

function missionPayload() {
    const m = mission.value;
    const weights = COMP_KEYS.reduce((acc, k) => ({ ...acc, [k]: Number(m.weights[k]) / 100 }), {});
    const filled = COMP_KEYS.every((k) => m.weights[k] !== '' && m.weights[k] !== null);

    return {
        day: Number(m.day) || 1,
        character: m.character,
        title: m.title,
        subject: m.subject,
        body: m.body,
        attachments: m.attachments,
        goal: m.goal,
        revealed_facts: m.revealed_facts,
        expected_behaviors: m.expected_behaviors.filter((e) => e.trim()),
        critical_mistakes: m.critical_mistakes.filter((e) => e.trim()),
        evaluation: m.evaluation.filter((e) => e.trim()),
        // أوزان جزئية لا تُرسَل إطلاقاً: النموذج يقبل غيابها الكامل ويرفض
        // مجموعاً خاطئاً، فإرسال نصفها يعني رفضاً مؤكداً بلا فائدة.
        weights: filled ? weights : undefined,
        branching: m.branching,
    };
}

function saveMission() {
    if (weightTotal.value !== 100) {
        return say(`مجموع الأوزان ${ar(weightTotal.value)}% — يجب أن يساوي 100%.`, true);
    }

    const url = `/api/admin/simulations/${current.value.id}/missions`;
    const payload = withRevision(missionPayload());

    return write(
        () => (mission.value.id ? axios.put(`${url}/${mission.value.id}`, payload) : axios.post(url, payload)),
        'حُفظت المهمة.',
    ).then((ok) => ok && (mission.value = null));
}

const deleteMission = (id) =>
    write(
        () => axios.delete(`/api/admin/simulations/${current.value.id}/missions/${id}`),
        'حُذفت المهمة.',
    );

function moveMission(index, delta) {
    const order = current.value.missions.map((m) => m.id);
    const target = index + delta;
    if (target < 0 || target >= order.length) return;

    [order[index], order[target]] = [order[target], order[index]];

    return write(
        () =>
            axios.put(
                `/api/admin/simulations/${current.value.id}/missions/order`,
                withRevision({ order }),
            ),
        'أُعيد الترتيب.',
    );
}

function toggleAttachment(id) {
    const at = mission.value.attachments;
    const index = at.indexOf(id);
    index === -1 ? at.push(id) : at.splice(index, 1);
}

/** الكشف مرجعٌ لا نسخ: المهمة تحمل معرّف الواقعة، ونصّها يبقى في القضية. */
function toggleFact(id) {
    const facts = mission.value.revealed_facts;
    const index = facts.indexOf(id);
    index === -1 ? facts.push(id) : facts.splice(index, 1);
}

function growRows(rows, index) {
    if (index === rows.length - 1 && rows[index].trim()) rows.push('');
}

onMounted(load);
</script>

<template>
    <Head title="المحاكاة" />

    <div class="wrap" dir="rtl">
        <div class="top">
            <h1>المحاكاة</h1>
            <Link class="btn ghost" href="/dashboard">لوحة التحكم</Link>
        </div>

        <!-- ================================================ الكتالوج -->
        <div v-if="!current" class="grid">
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>القضايا</h2>
                    <span class="hint">{{ list.length ? ar(list.length) + ' محاكاة' : '' }}</span></div>
                <div class="card-b">
                    <div v-if="list.length" class="table-wrap">
                    <table>
                        <thead><tr>
                            <th>الاسم</th><th>الحالة</th><th>المهام</th><th>المتدربون</th>
                            <th class="hide-sm">آخر تعديل</th><th><span class="sr-only">إجراءات</span></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="sim in list" :key="sim.id">
                                <td>
                                    <button class="linky" @click="open(sim.id)">{{ sim.name }}</button>
                                    <span v-if="sim.builtin" class="badge soft">مدمجة</span>
                                </td>
                                <td>
                                    <span class="badge" :class="sim.state">{{ STATE_AR[sim.state] }}</span>
                                    <span v-if="!sim.publishable && sim.state === 'draft'" class="hint"> غير مكتملة</span>
                                </td>
                                <td>{{ ar(sim.mission_count ?? 0) }}</td>
                                <td>{{ ar(sim.trainees_count ?? 0) }}</td>
                                <td class="hide-sm">
                                    {{ fmtTime(sim.updated_at) }}
                                    <span v-if="sim.updated_by" class="hint">— {{ sim.updated_by }}</span>
                                </td>
                                <td>
                                    <button class="btn now" @click="duplicate(sim)">نسخ</button>
                                    <button v-if="!sim.builtin" class="btn danger"
                                            @click="confirmDelete = sim.id">حذف</button>
                                    <span v-if="confirmDelete === sim.id" class="confirm">
                                        <button class="btn danger" @click="destroySim(sim)">تأكيد</button>
                                        <button class="btn ghost" @click="confirmDelete = null">إلغاء</button>
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <p v-else-if="!busy.list" class="empty">لا توجد محاكاة بعد.</p>
                </div>
            </div>

            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>محاكاة جديدة</h2>
                    <span class="hint">تبدأ مسودةً غير قابلة للإسناد حتى تكتمل وتُنشر</span></div>
                <div class="card-b">
                    <div class="frow">
                        <div class="fgroup">
                            <label>الاسم</label>
                            <input v-model="newSim.name" placeholder="مثال: نزاع عقد إيجار تجاري"
                                   @keyup.enter="createSim" />
                        </div>
                        <div class="fgroup">
                            <label>الوصف (اختياري)</label>
                            <input v-model="newSim.description" placeholder="سطر يعرّف القضية" />
                        </div>
                    </div>
                    <button class="btn" :disabled="busy.save" @click="createSim">إنشاء مسودة</button>
                </div>
            </div>
        </div>

        <!-- ================================================ المحرر -->
        <div v-else class="grid">
            <div class="card full">
                <div class="card-h">
                    <span class="cd"></span>
                    <h2>{{ current.name }}</h2>
                    <span class="badge" :class="current.state">{{ STATE_AR[current.state] }}</span>
                    <span v-if="current.builtin" class="badge soft">مدمجة</span>
                    <span class="hint">
                        نسخة {{ ar(current.revision) }}
                        <template v-if="current.updated_by"> — آخر تعديل {{ current.updated_by }}</template>
                    </span>
                    <button class="btn ghost" @click="close">رجوع إلى القضايا</button>
                </div>
                <div class="card-b">
                    <p v-if="readOnly" class="notice">
                        القضية المدمجة للقراءة فقط. لتعديلها أنشئ نسخة منها.
                        <button class="btn now" @click="duplicate(current)">نسخ وتحرير</button>
                    </p>

                    <template v-else>
                        <div class="frow">
                            <div class="fgroup"><label>الاسم</label><input v-model="current.name" /></div>
                            <div class="fgroup"><label>الوصف</label><input v-model="current.description" /></div>
                        </div>
                        <button class="btn ghost" :disabled="busy.save" @click="saveMeta">حفظ البيانات</button>

                        <div v-if="globalGaps.length" class="gaps">
                            <strong>ما يمنع النشر:</strong>
                            <ul><li v-for="(gap, i) in globalGaps" :key="i">{{ gap.message }}</li></ul>
                        </div>

                        <div class="toolbar">
                            <button v-if="current.state === 'draft'" class="btn"
                                    :disabled="busy.save || !current.validation?.publishable"
                                    @click="publish">نشر</button>
                            <button v-else class="btn ghost" :disabled="busy.save" @click="unpublish">إلغاء النشر</button>
                            <span v-if="current.state === 'draft' && !current.validation?.publishable" class="hint">
                                أكمل النواقص أولاً.
                            </span>
                        </div>
                    </template>
                </div>
            </div>

            <div class="card full">
                <div class="tabs" role="tablist">
                    <button v-for="tb in [
                        { id: 'case', label: 'القضية الكاملة' },
                        { id: 'cast', label: 'الطاقم' },
                        { id: 'docs', label: 'المستندات' },
                        { id: 'missions', label: 'المهام' },
                    ]" :key="tb.id" type="button" role="tab" class="tab"
                        :class="{ on: editorTab === tb.id }" @click="editorTab = tb.id">{{ tb.label }}</button>
                </div>

                <!-- ------------------------------------- القضية الكاملة -->
                <div v-show="editorTab === 'case'" class="card-b">
                    <p class="notice secret">
                        <strong>سرّية — لا تصل المتدرب أبداً.</strong>
                        هذه هي حقيقة القضية كما يعرفها المقيّم منذ المهمة الأولى: يقيس عليها صحة ما
                        يكتبه المتدرب، ولا يخصم عليه ما لم تكشفه له مهمة. لا يظهر شيء منها في البريد
                        ولا في المرفقات.
                    </p>

                    <template v-if="caseForm">
                        <div v-for="[key, label, hint, rows] in CASE_TEXTS" :key="key" class="fgroup">
                            <label>{{ label }}</label>
                            <textarea v-model="caseForm[key]" :rows="rows" :disabled="readOnly"></textarea>
                            <span class="field-hint">{{ hint }}</span>
                        </div>

                        <div class="fgroup">
                            <label>أطراف القضية</label>
                            <div v-for="(p, i) in caseForm.parties" :key="'p' + i" class="frow">
                                <div class="fgroup"><input v-model="p.name" placeholder="الاسم" :disabled="readOnly"
                                    @input="growObjects(caseForm.parties, { key: '', name: '', role: '', description: '' })" /></div>
                                <div class="fgroup"><input v-model="p.role" placeholder="الصفة" :disabled="readOnly" /></div>
                                <div class="fgroup"><input v-model="p.description" placeholder="وصف موجز" :disabled="readOnly" /></div>
                            </div>
                        </div>

                        <div class="fgroup">
                            <label>التسلسل الزمني</label>
                            <div v-for="(t, i) in caseForm.timeline" :key="'t' + i" class="frow">
                                <div class="fgroup narrow"><input v-model="t.date" placeholder="التاريخ" :disabled="readOnly" /></div>
                                <div class="fgroup"><input v-model="t.event" placeholder="الحدث" :disabled="readOnly"
                                    @input="growObjects(caseForm.timeline, { date: '', event: '' })" /></div>
                            </div>
                        </div>

                        <div class="fgroup">
                            <label>وقائع القضية</label>
                            <span class="field-hint">
                                المعرّف هو ما تشير إليه المهمة عند كشف الواقعة. الواقعة الخفيّة يعرفها
                                المقيّم ولا يجوز كشفها في أي مهمة.
                            </span>
                            <div v-for="(f, i) in caseForm.facts" :key="'f' + i" class="frow">
                                <div class="fgroup narrow"><input v-model="f.id" placeholder="delivery_delay" :disabled="readOnly" /></div>
                                <div class="fgroup"><input v-model="f.text" placeholder="نص الواقعة" :disabled="readOnly"
                                    @input="growObjects(caseForm.facts, { id: '', text: '', hidden: false })" /></div>
                                <div class="fgroup narrow">
                                    <label class="inline">
                                        <input v-model="f.hidden" type="checkbox" :disabled="readOnly" /> خفيّة
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div v-for="[key, label] in CASE_LISTS" :key="key" class="fgroup">
                            <label>{{ label }}</label>
                            <input v-for="(_, i) in caseForm[key]" :key="i" v-model="caseForm[key][i]"
                                   class="stacked" :disabled="readOnly" @input="growRows(caseForm[key], i)" />
                        </div>

                        <button v-if="!readOnly" class="btn" :disabled="busy.save" @click="saveFullCase">
                            حفظ القضية الكاملة
                        </button>
                    </template>
                </div>

                <!-- ---------------------------------------------- المهام -->
                <div v-show="editorTab === 'missions'" class="card-b">
                    <div class="table-wrap" v-if="current.missions.length">
                    <table>
                        <thead><tr><th>#</th><th>اليوم</th><th>العنوان</th><th>المرسِل</th><th>الحالة</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="(m, i) in current.missions" :key="m.id">
                                <td>{{ ar(m.id) }}</td>
                                <td>{{ ar(m.day) }}</td>
                                <td><button class="linky" @click="editMission(m)">{{ m.title || '(بلا عنوان)' }}</button></td>
                                <td>{{ m.character || '—' }}</td>
                                <td>
                                    <span v-if="gapsFor(m.id).length" class="badge draft">
                                        ينقصها {{ ar(gapsFor(m.id).length) }}
                                    </span>
                                    <span v-else class="badge published">مكتملة</span>
                                </td>
                                <td v-if="!readOnly">
                                    <button class="btn now" :disabled="i === 0" @click="moveMission(i, -1)">↑</button>
                                    <button class="btn now" :disabled="i === current.missions.length - 1"
                                            @click="moveMission(i, 1)">↓</button>
                                    <button class="btn danger" @click="deleteMission(m.id)">حذف</button>
                                </td>
                                <td v-else></td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <p v-else class="empty">لا مهام بعد.</p>

                    <button v-if="!readOnly && !mission" class="btn" @click="editMission(null)">إضافة مهمة</button>

                    <!-- محرر المهمة -->
                    <div v-if="mission" class="editor">
                        <h3>{{ mission.id ? `المهمة ${ar(mission.id)}` : 'مهمة جديدة' }}</h3>

                        <div class="frow">
                            <div class="fgroup"><label>اليوم</label>
                                <input v-model.number="mission.day" type="number" min="1" /></div>
                            <div class="fgroup"><label>الشخصية المرسِلة</label>
                                <select v-model="mission.character">
                                    <option value="">—</option>
                                    <option v-for="c in current.characters" :key="c.key" :value="c.key">
                                        {{ c.name }} — {{ c.role }}
                                    </option>
                                </select>
                                <span class="field-hint">سطر المرسِل يُشتق من الشخصية؛ لا يُكتب يدوياً.</span>
                            </div>
                        </div>

                        <div class="fgroup"><label>عنوان المهمة</label><input v-model="mission.title" /></div>
                        <div class="fgroup"><label>موضوع البريد</label><input v-model="mission.subject" /></div>
                        <div class="fgroup"><label>نص البريد</label>
                            <textarea v-model="mission.body" rows="7"></textarea></div>

                        <div class="fgroup">
                            <label>المرفقات</label>
                            <div class="picker">
                                <button v-for="d in current.documents" :key="d.id" type="button"
                                        class="chip" :class="{ on: mission.attachments.includes(d.id) }"
                                        @click="toggleAttachment(d.id)">{{ d.title }}</button>
                                <span v-if="!current.documents.length" class="hint">لا مستندات في هذه المحاكاة بعد.</span>
                            </div>
                        </div>

                        <div class="fgroup">
                            <label>الوقائع المكشوفة في هذه المهمة</label>
                            <div class="picker">
                                <button v-for="f in visibleFacts" :key="f.id" type="button"
                                        class="chip" :class="{ on: mission.revealed_facts.includes(f.id) }"
                                        :title="f.text" @click="toggleFact(f.id)">{{ f.id }}</button>
                                <span v-if="!visibleFacts.length" class="hint">
                                    لا وقائع في القضية الكاملة بعد — اكتبها في تبويب «القضية الكاملة».
                                </span>
                            </div>
                            <span class="field-hint">
                                ما يُكشف هنا يصير معلوماً للمتدرب من هذه المهمة فصاعداً، ويجوز للمقيّم
                                أن يحاسبه عليه. ما لم يُكشف لا يُخصم عليه.
                            </span>
                        </div>

                        <div class="fgroup"><label>هدف المهمة</label>
                            <textarea v-model="mission.goal" rows="2"></textarea></div>

                        <div class="fgroup">
                            <label>السلوك المتوقع من متدرب كفء</label>
                            <input v-for="(_, i) in mission.expected_behaviors" :key="i"
                                   v-model="mission.expected_behaviors[i]" class="stacked"
                                   @input="growRows(mission.expected_behaviors, i)" />
                        </div>

                        <div class="fgroup">
                            <label>أخطاء جسيمة في هذه المهمة</label>
                            <input v-for="(_, i) in mission.critical_mistakes" :key="i"
                                   v-model="mission.critical_mistakes[i]" class="stacked"
                                   @input="growRows(mission.critical_mistakes, i)" />
                        </div>

                        <div class="fgroup">
                            <label>معايير التقييم</label>
                            <input v-for="(_, i) in mission.evaluation" :key="i"
                                   v-model="mission.evaluation[i]" class="stacked"
                                   @input="growRows(mission.evaluation, i)" />
                        </div>

                        <div class="fgroup">
                            <label>أوزان الكفاءات
                                <span :class="weightTotal === 100 ? 'ok' : 'bad'">
                                    (المجموع {{ ar(weightTotal) }}%)
                                </span>
                            </label>
                            <div class="frow">
                                <div v-for="key in COMP_KEYS" :key="key" class="fgroup narrow">
                                    <label>{{ COMP_AR[key] }}</label>
                                    <input v-model.number="mission.weights[key]" type="number" min="0" max="100" />
                                </div>
                            </div>
                        </div>

                        <div v-for="s in ['excellent', 'average', 'poor']" :key="s" class="fgroup">
                            <label>رد الشخصية عند {{ STATUS_AR[s] }}</label>
                            <textarea v-model="mission.branching[s].reply_guidance" rows="2"></textarea>
                            <input v-model="mission.branching[s].next_action" class="stacked"
                                   placeholder="الخطوة التالية" />
                        </div>

                        <div class="frow">
                            <button class="btn" :disabled="busy.save" @click="saveMission">حفظ المهمة</button>
                            <button class="btn ghost" @click="mission = null">إلغاء</button>
                            <span v-if="current.state === 'draft'" class="hint">
                                المسودة تحفظ الناقص؛ الاكتمال مطلوب عند النشر.
                            </span>
                        </div>
                    </div>
                </div>

                <!-- ---------------------------------------------- الطاقم -->
                <div v-show="editorTab === 'cast'" class="card-b">
                    <div class="table-wrap" v-if="current.characters.length">
                    <table>
                        <thead><tr><th>الاسم</th><th>الدور</th><th>الصندوق</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="c in current.characters" :key="c.key">
                                <td><button class="linky" @click="editCharacter(c)">{{ c.name }}</button></td>
                                <td>{{ c.role || '—' }}</td>
                                <td class="mono">{{ c.mailbox }}</td>
                                <td v-if="!readOnly">
                                    <button class="btn danger" @click="deleteCharacter(c.key)">حذف</button>
                                </td>
                                <td v-else></td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <p v-else class="empty">لا شخصيات بعد.</p>

                    <button v-if="!readOnly && !character" class="btn"
                            :disabled="!mailboxes.length" @click="editCharacter(null)">إضافة شخصية</button>
                    <p v-if="!readOnly && !mailboxes.length" class="hint">
                        كل صناديق البريد المهيَّأة مرتبطة بشخصيات في هذه المحاكاة.
                    </p>

                    <div v-if="character" class="editor">
                        <div class="frow">
                            <div class="fgroup"><label>المعرّف</label>
                                <input v-model="character.key" :disabled="!character.isNew" placeholder="partner" /></div>
                            <div class="fgroup"><label>الاسم</label><input v-model="character.name" /></div>
                        </div>
                        <div class="fgroup"><label>الدور</label><input v-model="character.role" /></div>
                        <div class="fgroup">
                            <label>صندوق البريد</label>
                            <select v-model="character.mailbox">
                                <option value="">—</option>
                                <option v-if="character.mailbox" :value="character.mailbox">{{ character.mailbox }}</option>
                                <option v-for="m in mailboxes" :key="m" :value="m">{{ m }}</option>
                            </select>
                            <span class="field-hint">الصناديق المهيَّأة في النظام فقط، وصندوق لشخصية واحدة.</span>
                        </div>
                        <div class="fgroup">
                            <label>السمات</label>
                            <input v-for="(_, i) in character.personality" :key="i"
                                   v-model="character.personality[i]" class="stacked"
                                   @input="growRows(character.personality, i)" />
                        </div>
                        <div class="fgroup"><label>التوقيع</label>
                            <textarea v-model="character.signature" rows="2"></textarea></div>
                        <div class="frow">
                            <button class="btn" :disabled="busy.save" @click="saveCharacter">حفظ</button>
                            <button class="btn ghost" @click="character = null">إلغاء</button>
                        </div>
                    </div>
                </div>

                <!-- ---------------------------------------------- المستندات -->
                <div v-show="editorTab === 'docs'" class="card-b">
                    <div class="table-wrap" v-if="current.documents.length">
                    <table>
                        <thead><tr><th>العنوان</th><th>المعرّف</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="d in current.documents" :key="d.id">
                                <td><button class="linky" @click="editDocument(d)">{{ d.title }}</button></td>
                                <td class="mono">{{ d.id }}</td>
                                <td v-if="!readOnly">
                                    <button class="btn danger" @click="deleteDocument(d.id)">حذف</button>
                                </td>
                                <td v-else></td>
                            </tr>
                        </tbody>
                    </table>
                    </div>
                    <p v-else class="empty">لا مستندات بعد.</p>

                    <button v-if="!readOnly && !document_" class="btn" @click="editDocument(null)">إضافة مستند</button>

                    <div v-if="document_" class="editor">
                        <div class="frow">
                            <div class="fgroup"><label>المعرّف</label>
                                <input v-model="document_.id" :disabled="!document_.isNew" placeholder="lease_contract" /></div>
                            <div class="fgroup"><label>العنوان</label><input v-model="document_.title" /></div>
                        </div>
                        <div class="fgroup"><label>النص</label>
                            <textarea v-model="document_.content" rows="10"></textarea>
                            <span class="field-hint">يُحوَّل إلى PDF عربي ويُرفق بالمهام التي تختاره.</span></div>
                        <div class="fgroup"><label>دلالة المستند <span class="badge soft">سرّية</span></label>
                            <textarea v-model="document_.significance" rows="4"></textarea>
                            <span class="field-hint">
                                ما يعنيه هذا المستند في القضية ولماذا هو مهم — للمقيّم وحده،
                                ولا يظهر في الـ PDF الذي يصل المتدرب.
                            </span></div>
                        <div class="frow">
                            <button class="btn" :disabled="busy.save" @click="saveDocument">حفظ</button>
                            <button class="btn ghost" @click="document_ = null">إلغاء</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div id="toast" :class="{ show: toast.msg, error: toast.error }">{{ toast.msg }}</div>
    </div>
</template>

<style scoped>
/* البدائيات المشتركة (‎.card‎/‎.btn‎/الجداول/التبويبات/‎.badge‎/‎.linky‎/‎.mono‎) في
   app.css تحت ‎.wrap‎ — لا تُكرَّر هنا. هذا ما يخص التأليف وحده. */
.fgroup textarea,.fgroup select{width:100%;font:inherit;font-size:13.5px;color:var(--ink);
  border:1.5px solid var(--line);border-radius:10px;padding:8px 12px;transition:border-color .15s}
.fgroup textarea{resize:vertical;line-height:1.9}
.fgroup textarea:focus,.fgroup select:focus{outline:none;border-color:var(--mint)}
.stacked{margin-top:6px}
.picker{display:flex;flex-wrap:wrap;gap:6px}
.chip{cursor:pointer;font:inherit;font-size:12.5px;font-weight:700;color:var(--ink-soft);
  background:var(--milky);border:1.5px solid var(--line);border-radius:20px;padding:5px 13px;transition:.15s}
.chip:hover{border-color:var(--mint-line)}
.chip.on{background:var(--mint);border-color:var(--mint);color:#fff}
.gaps{margin:12px 0;padding:11px 15px;border-radius:12px;background:#fff;
  border:1px solid rgba(223,163,43,.45)}
.gaps strong{font-size:12.5px;color:#8a6414}
.gaps ul{margin:6px 0 0;padding-inline-start:18px;font-size:12.5px;color:var(--ink-soft)}
.notice{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 15px;border-radius:12px;
  background:var(--mint-tint);border:1px solid var(--mint-line);font-size:13px}
.notice .btn{margin-inline-start:auto}
/* القضية الكاملة: لونٌ مختلف عن بقية البطاقات عمداً. المشرف الذي يكتب هنا يجب
   أن يرى بلا قراءة أنه في منطقة لا يراها المتدرب. */
.notice.secret{display:block;background:#fff8e6;border-color:rgba(223,163,43,.45);color:var(--ink-soft)}
.notice.secret strong{color:#8a6414}
.meta{display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:11.5px;color:var(--ink-faint)}
.ok{color:var(--mint-deep)}
.bad{color:#8a6414}
/* شريط أدوات المحرر: أزرار النشر بعيدة عن حقول الاسم، فلا يُنقر النشر سهواً. */
.toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding-top:12px;
  border-top:1px solid var(--line-soft);margin-top:4px}
</style>
