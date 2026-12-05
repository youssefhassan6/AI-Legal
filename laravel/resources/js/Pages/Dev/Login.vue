<script setup>
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { reactive, ref } from 'vue';

const form = reactive({ email: '', password: '' });
const err = ref('');
const busy = ref(false);

async function submit() {
    busy.value = true;
    err.value = '';
    try {
        await axios.post('/dev/login', form);
        router.visit('/dev');
    } catch (e) {
        err.value = e.response?.data?.message || 'ACCESS DENIED';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head title="ops console — auth" />
    <div class="console" dir="ltr">
        <div class="scanlines"></div>
        <form class="term" @submit.prevent="submit">
            <div class="titlebar">
                <span class="dot r"></span><span class="dot y"></span><span class="dot g"></span>
                <span class="title">legal-sim :: ops console</span>
            </div>
            <div class="term-body">
                <p class="banner">
                    ┌─ RESTRICTED ─────────────────┐<br />
                    │&nbsp;&nbsp;developer access only&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;│<br />
                    └──────────────────────────────┘
                </p>
                <label>&gt; identity</label>
                <input v-model="form.email" type="email" autocomplete="username" spellcheck="false" required />
                <label>&gt; passphrase</label>
                <input v-model="form.password" type="password" autocomplete="current-password" required />
                <p v-if="err" class="err">✗ {{ err }}</p>
                <button class="enter" :disabled="busy">
                    {{ busy ? 'AUTHENTICATING…' : 'AUTHENTICATE ⏎' }}
                </button>
            </div>
        </form>
    </div>
</template>

<style scoped>
@import url('https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600;700&display=swap');

.console{
    min-height:100vh;width:100%;display:grid;place-items:center;padding:20px;
    background:
        radial-gradient(ellipse 80% 60% at 50% -10%, rgba(255,180,84,.07), transparent 60%),
        #0a0c10;
    font-family:'IBM Plex Mono',ui-monospace,Menlo,Consolas,monospace;
    color:#d6e2f0;position:relative;overflow:hidden;
}
.scanlines{position:fixed;inset:0;pointer-events:none;opacity:.5;
    background:repeating-linear-gradient(0deg,transparent 0 2px,rgba(0,0,0,.18) 2px 4px)}
.term{width:min(430px,94vw);background:#10141b;border:1px solid #232c3a;border-radius:8px;
    box-shadow:0 0 0 1px rgba(0,0,0,.4),0 30px 80px rgba(0,0,0,.6),0 0 46px rgba(255,180,84,.05);
    animation:rise .5s cubic-bezier(.2,.9,.3,1) both}
@keyframes rise{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}
.titlebar{display:flex;align-items:center;gap:7px;padding:11px 14px;border-bottom:1px solid #232c3a;background:#0d1016;border-radius:8px 8px 0 0}
.dot{width:11px;height:11px;border-radius:50%}
.dot.r{background:#ff6b5e}.dot.y{background:#ffb454}.dot.g{background:#3ddc97}
.title{margin-left:8px;font-size:11.5px;color:#5f7188;letter-spacing:.06em}
.term-body{padding:24px 26px 28px}
.banner{font-size:11.5px;line-height:1.5;color:#ffb454;margin-bottom:22px;white-space:nowrap;overflow:hidden}
label{display:block;font-size:10.5px;font-weight:600;letter-spacing:.18em;text-transform:uppercase;color:#5f7188;margin:16px 0 6px}
input{width:100%;font-family:inherit;font-size:13.5px;color:#d6e2f0;background:#0a0c10;
    border:1px solid #232c3a;border-radius:5px;padding:10px 12px;outline:none;caret-color:#ffb454;transition:border-color .15s,box-shadow .15s}
input:focus{border-color:#ffb454;box-shadow:0 0 0 1px rgba(255,180,84,.35),0 0 18px rgba(255,180,84,.08);--tw-ring-color:transparent}
.err{font-size:12px;color:#ff6b5e;margin-top:14px;animation:blinkin .18s steps(2) 3}
@keyframes blinkin{50%{opacity:0}}
.enter{width:100%;cursor:pointer;margin-top:24px;font-family:inherit;font-size:12.5px;font-weight:700;
    letter-spacing:.14em;color:#0a0c10;background:#ffb454;border:0;border-radius:5px;padding:12px;transition:.15s}
.enter:hover:not(:disabled){background:#ffc678;box-shadow:0 0 24px rgba(255,180,84,.35)}
.enter:disabled{opacity:.55;cursor:wait}
</style>
