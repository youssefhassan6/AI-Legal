<script setup>
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';

axios.interceptors.response.use(
    (r) => r,
    (e) => {
        if ([401, 419].includes(e.response?.status)) router.visit('/dev/login');
        return Promise.reject(e);
    },
);

const overview = ref({});
const envRows = ref([]);
const edits = reactive({});
const logWhich = ref('deploy');
const logText = ref('');
const logEl = ref(null);
const busy = reactive({});
const toast = reactive({ msg: '', error: false });

let toastTimer;
const showToast = (msg, error = false) => {
    toast.msg = msg;
    toast.error = error;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (toast.msg = ''), 5000);
};
const errMsg = (e) => e.response?.data?.message || 'error';

async function loadOverview() {
    try { overview.value = (await axios.get('/dev/api/overview')).data; } catch {}
}
async function loadEnv() {
    envRows.value = (await axios.get('/dev/api/env')).data;
}
async function loadLog() {
    try {
        const wasBottom = logEl.value && logEl.value.scrollHeight - logEl.value.scrollTop - logEl.value.clientHeight < 40;
        logText.value = (await axios.get('/dev/api/logs', { params: { which: logWhich.value } })).data.text;
        if (wasBottom) await nextTick().then(() => logEl.value && (logEl.value.scrollTop = logEl.value.scrollHeight));
    } catch (e) { logText.value = errMsg(e); }
}
function pickLog(which) {
    logWhich.value = which;
    logText.value = '…';
    loadLog();
}

async function action(name, url, confirmMsg = null) {
    if (confirmMsg && !window.confirm(confirmMsg)) return;
    busy[name] = true;
    try {
        const r = await axios.post(url);
        showToast(r.data.message || 'done');
        loadOverview();
    } catch (e) { showToast(errMsg(e), true); }
    finally { busy[name] = false; }
}

async function saveEnv(row) {
    const value = edits[row.file + row.key];
    if (value === undefined || value === '') return;
    busy[row.key] = true;
    try {
        const r = await axios.put('/dev/api/env', { file: row.file, key: row.key, value });
        showToast(r.data.message);
        delete edits[row.file + row.key];
        loadEnv();
    } catch (e) { showToast(errMsg(e), true); }
    finally { busy[row.key] = false; }
}

function logout() {
    router.post('/dev/logout');
}

let interval;
onMounted(() => {
    loadOverview();
    loadEnv();
    loadLog();
    interval = setInterval(() => { loadOverview(); loadLog(); }, 7000);
});
onUnmounted(() => clearInterval(interval));
</script>

<template>
    <Head title="ops console" />
    <div class="console" dir="ltr">
        <div class="scanlines"></div>
        <div class="shell">

            <header class="bar">
                <span class="sig">legal-sim<b>::</b>ops<span class="cursor">▮</span></span>
                <span class="crumb">/ production / 13.48.47.229</span>
                <span class="spacer"></span>
                <span class="clock">{{ overview.server_time || '—' }} UTC</span>
                <button class="btn ghost sm" @click="logout">EXIT</button>
            </header>

            <!-- readouts -->
            <section class="readouts">
                <div class="ro" style="--d:.05s">
                    <span class="k">agent.service</span>
                    <span class="v" :class="overview.agent_service === 'active' ? 'ok' : 'bad'">
                        <span class="led" :class="overview.agent_service === 'active' ? 'ok' : 'bad'"></span>
                        {{ overview.agent_service || '·' }} / http {{ overview.agent_http ?? '—' }}
                    </span>
                </div>
                <div class="ro" style="--d:.1s">
                    <span class="k">deploy.head</span>
                    <span class="v amber">{{ overview.commit || '·' }}</span>
                    <span v-if="overview.pending_deploy" class="pending">⏳ deploy queued</span>
                </div>
                <div class="ro" style="--d:.15s">
                    <span class="k">disk.root</span>
                    <span class="v">{{ overview.disk_free_gb }} GB free / {{ overview.disk_total_gb }} GB</span>
                    <span class="meta">php {{ overview.php }} · laravel {{ overview.laravel }}</span>
                </div>
            </section>

            <!-- actions -->
            <section class="panel" style="--d:.2s">
                <div class="panel-h"><span class="ph-tag">01</span> ACTIONS</div>
                <div class="panel-b actions">
                    <button class="btn primary" :disabled="busy.deploy"
                            @click="action('deploy', '/dev/api/deploy', 'Pull latest main from GitHub and redeploy everything?')">
                        ▲ DEPLOY NOW
                    </button>
                    <button class="btn ghost" :disabled="busy.cache" @click="action('cache', '/dev/api/clear-cache')">
                        ⟳ REBUILD CACHES
                    </button>
                    <button class="btn danger" :disabled="busy.agent"
                            @click="action('agent', '/dev/api/restart-agent', 'Restart the Python agent service?')">
                        ⏻ RESTART AGENT
                    </button>
                </div>
            </section>

            <!-- env -->
            <section class="panel" style="--d:.25s">
                <div class="panel-h"><span class="ph-tag">02</span> ENVIRONMENT
                    <span class="ph-hint">secrets display masked · saving reloads config / restarts agent</span>
                </div>
                <div class="panel-b">
                    <div v-for="row in envRows" :key="row.file + row.key" class="env-row">
                        <div class="env-id">
                            <span class="env-key">{{ row.key }}</span>
                            <span class="env-file" :class="row.file">{{ row.file === 'agent' ? 'py' : 'php' }}</span>
                        </div>
                        <span class="env-cur" :class="{ unset: !row.set }">{{ row.set ? (row.value || '(set)') : '(unset)' }}</span>
                        <input v-model="edits[row.file + row.key]" :placeholder="'new value…'" spellcheck="false" />
                        <button class="btn sm ghost" :disabled="busy[row.key] || !edits[row.file + row.key]" @click="saveEnv(row)">SET</button>
                    </div>
                </div>
            </section>

            <!-- logs -->
            <section class="panel" style="--d:.3s">
                <div class="panel-h"><span class="ph-tag">03</span> LOGS
                    <span class="spacer"></span>
                    <div class="tabs">
                        <button v-for="w in ['deploy', 'laravel', 'agent']" :key="w"
                                class="tab" :class="{ on: logWhich === w }" @click="pickLog(w)">{{ w }}</button>
                    </div>
                </div>
                <pre ref="logEl" class="log">{{ logText || '(empty)' }}</pre>
            </section>

        </div>
    </div>

    <div id="toast" :class="{ show: toast.msg, error: toast.error }" dir="ltr">{{ toast.msg }}</div>
</template>

<style scoped>
@import url('https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600;700&display=swap');

.console{
    min-height:100vh;width:100%;
    background:
        radial-gradient(ellipse 70% 50% at 50% -10%, rgba(255,180,84,.06), transparent 60%),
        #0a0c10;
    font-family:'IBM Plex Mono',ui-monospace,Menlo,Consolas,monospace;
    color:#d6e2f0;position:relative;
}
.scanlines{position:fixed;inset:0;pointer-events:none;opacity:.45;
    background:repeating-linear-gradient(0deg,transparent 0 2px,rgba(0,0,0,.16) 2px 4px)}
.shell{max-width:1060px;margin:0 auto;padding:26px 22px 70px;position:relative}

.bar{display:flex;align-items:center;gap:14px;padding:0 2px 18px;border-bottom:1px solid #232c3a;margin-bottom:22px}
.sig{font-size:15px;font-weight:700;letter-spacing:.02em}
.sig b{color:#ffb454}
.cursor{color:#ffb454;margin-left:2px;animation:blink 1.1s steps(2) infinite}
@keyframes blink{50%{opacity:0}}
.crumb{font-size:11px;color:#5f7188}
.spacer{flex:1}
.clock{font-size:11px;color:#5f7188}

.readouts{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:16px}
.ro{background:#10141b;border:1px solid #232c3a;border-radius:7px;padding:13px 16px;
    display:flex;flex-direction:column;gap:4px;animation:rise .45s cubic-bezier(.2,.9,.3,1) both;animation-delay:var(--d)}
.ro .k{font-size:10px;font-weight:600;letter-spacing:.18em;text-transform:uppercase;color:#5f7188}
.ro .v{font-size:12.5px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ro .v.ok{color:#3ddc97}
.ro .v.bad{color:#ff6b5e}
.ro .v.amber{color:#ffb454}
.ro .meta,.ro .pending{font-size:10.5px;color:#5f7188}
.ro .pending{color:#ffb454}
.led{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px;vertical-align:1px}
.led.ok{background:#3ddc97;box-shadow:0 0 8px #3ddc97;animation:pulse 2s infinite}
.led.bad{background:#ff6b5e;box-shadow:0 0 8px #ff6b5e}
@keyframes pulse{50%{opacity:.5}}
@keyframes rise{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}

.panel{background:#10141b;border:1px solid #232c3a;border-radius:7px;margin-bottom:16px;overflow:hidden;
    animation:rise .45s cubic-bezier(.2,.9,.3,1) both;animation-delay:var(--d)}
.panel-h{display:flex;align-items:center;gap:10px;padding:11px 16px;border-bottom:1px solid #232c3a;
    font-size:11px;font-weight:700;letter-spacing:.22em;background:#0d1016}
.ph-tag{color:#ffb454;font-weight:600;letter-spacing:.08em}
.ph-hint{font-size:10px;font-weight:400;letter-spacing:.04em;text-transform:none;color:#5f7188}
.panel-b{padding:15px 16px}
.actions{display:flex;gap:10px;flex-wrap:wrap}

.btn{cursor:pointer;font-family:inherit;font-size:11.5px;font-weight:700;letter-spacing:.12em;
    border-radius:5px;padding:10px 20px;transition:.15s;border:1px solid transparent}
.btn:disabled{opacity:.45;cursor:wait}
.btn.primary{color:#0a0c10;background:#ffb454}
.btn.primary:hover:not(:disabled){background:#ffc678;box-shadow:0 0 22px rgba(255,180,84,.35)}
.btn.ghost{color:#ffb454;background:transparent;border-color:#3a2f1c}
.btn.ghost:hover:not(:disabled){border-color:#ffb454;background:rgba(255,180,84,.06)}
.btn.danger{color:#ff6b5e;background:transparent;border-color:#3c2320}
.btn.danger:hover:not(:disabled){border-color:#ff6b5e;background:rgba(255,107,94,.07)}
.btn.sm{padding:7px 14px;font-size:10.5px}

.env-row{display:grid;grid-template-columns:230px minmax(90px,1fr) minmax(150px,1fr) auto;gap:10px;align-items:center;
    padding:9px 0;border-bottom:1px solid #1a212c}
.env-row:last-child{border-bottom:0}
.env-id{display:flex;align-items:center;gap:8px;min-width:0}
.env-key{font-size:12px;font-weight:600;color:#d6e2f0;overflow:hidden;text-overflow:ellipsis}
.env-file{font-size:9px;font-weight:700;letter-spacing:.1em;border-radius:3px;padding:2px 6px}
.env-file.agent{color:#3ddc97;background:rgba(61,220,151,.1)}
.env-file.laravel{color:#7aa7ff;background:rgba(122,167,255,.1)}
.env-cur{font-size:11px;color:#8fa3ba;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.env-cur.unset{color:#5f7188;font-style:italic}
input{width:100%;font-family:inherit;font-size:12px;color:#d6e2f0;background:#0a0c10;
    border:1px solid #232c3a;border-radius:5px;padding:8px 11px;outline:none;caret-color:#ffb454;transition:border-color .15s,box-shadow .15s}
input:focus{border-color:#ffb454;box-shadow:0 0 0 1px rgba(255,180,84,.3);--tw-ring-color:transparent}
input::placeholder{color:#3d4a5c}

.tabs{display:flex;gap:6px}
.tab{cursor:pointer;font-family:inherit;font-size:10.5px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;
    color:#5f7188;background:transparent;border:1px solid #232c3a;border-radius:4px;padding:4px 13px;transition:.15s}
.tab:hover{color:#d6e2f0}
.tab.on{color:#0a0c10;background:#ffb454;border-color:#ffb454}
.log{background:#07090c;color:#9fb4a6;font-size:11.5px;line-height:1.65;padding:15px 17px;
    max-height:430px;overflow:auto;white-space:pre-wrap;font-family:inherit;
    text-shadow:0 0 6px rgba(159,180,166,.12)}
.log::-webkit-scrollbar{width:9px}
.log::-webkit-scrollbar-thumb{background:#232c3a;border-radius:5px}

#toast{position:fixed;bottom:24px;left:50%;transform:translate(-50%,14px);z-index:60;max-width:min(480px,88vw);
    padding:12px 22px;border-radius:6px;background:#161c26;border:1px solid #ffb454;color:#ffd9a0;
    font-family:'IBM Plex Mono',monospace;font-size:12px;opacity:0;transition:.3s;pointer-events:none;text-align:center}
#toast.show{opacity:1;transform:translate(-50%,0)}
#toast.error{border-color:#ff6b5e;color:#ffb3ab}

@media(max-width:780px){
    .readouts{grid-template-columns:1fr}
    .env-row{grid-template-columns:1fr;gap:6px}
    .crumb{display:none}
}
</style>
