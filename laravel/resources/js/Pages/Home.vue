<script setup>
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { reactive, ref } from 'vue';

const form = reactive({ email: '', website: '' }); // website = honeypot
const busy = ref(false);
const done = ref(false);
const doneMsg = ref('');
const error = ref('');

async function submit() {
    error.value = '';
    if (!form.email.trim()) {
        error.value = 'يرجى إدخال بريدك الإلكتروني.';
        return;
    }
    busy.value = true;
    try {
        const { data } = await axios.post('/api/request-access', {
            email: form.email,
            website: form.website,
        });
        doneMsg.value = data.message || 'تم استلام طلبك بنجاح.';
        done.value = true;
    } catch (e) {
        error.value =
            e.response?.data?.errors?.email?.[0] ||
            e.response?.data?.message ||
            (e.response?.status === 429
                ? 'محاولات كثيرة — يرجى المحاولة بعد قليل.'
                : 'تعذّر إرسال الطلب، حاول مرة أخرى.');
    } finally {
        busy.value = false;
    }
}

</script>

<template>
    <Head title="المحاكاة القانونية العملية" />

    <div class="page">
        <div class="shell">
            <!-- اللوحة التعريفية -->
            <aside class="brandside">
                <div class="bs-top">
                    <span class="badge-logo"><img src="/images/logo-zco.jpeg" alt="" /></span>
                    <span class="firm">الزمخشري ومشاركوه<small>للمحاماة</small></span>
                </div>

                <div class="bs-mid">
                    <span class="kicker">مرحلة المحاكاة العملية</span>
                    <h1>أنت الآن في قلب التجربة</h1>
                    <p class="lead">
                        ستواجه ثماني مهام قانونية مترابطة تحاكي تحديات العمل اليومية،
                        وستتفاعل مع العملاء والوثائق والرسائل الإلكترونية لاتخاذ القرارات
                        وصياغة الحلول بثقة.
                    </p>
                </div>
                <!-- زخرفة الظرف -->
                <svg class="envelope" viewBox="0 0 120 96" fill="none" aria-hidden="true">
                    <rect x="3" y="3" width="114" height="90" rx="12" stroke="currentColor" stroke-width="2.5" />
                    <path d="M6 12 60 54 114 12" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" />
                </svg>
            </aside>

            <!-- لوحة الانضمام -->
            <main class="joinside" role="main">
                <transition name="swap" mode="out-in">
                    <!-- حالة النجاح -->
                    <div v-if="done" key="done" class="success" role="status">
                        <div class="check" aria-hidden="true">✓</div>
                        <h2>تم استلام طلبك</h2>
                        <p>{{ doneMsg }}</p>
                    </div>

                    <!-- النموذج -->
                    <div v-else key="form" class="join">
                        <h2>ادخل بريدك الإلكتروني</h2>
                        <p class="sub">فالقضية الأولى بانتظارك.</p>

                        <form class="form" novalidate @submit.prevent="submit">
                            <label class="sr-only" for="email">البريد الإلكتروني</label>
                            <div class="field" :class="{ bad: !!error }">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <rect x="3" y="5" width="18" height="14" rx="3" stroke="currentColor" stroke-width="1.7" />
                                    <path d="M4 7l8 6 8-6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                                </svg>
                                <input id="email" v-model="form.email" type="email" inputmode="email"
                                       autocomplete="email" dir="ltr" placeholder="بريدك الإلكتروني" :aria-invalid="!!error" />
                            </div>

                            <!-- honeypot -->
                            <div class="hp" aria-hidden="true">
                                <label>لا تملأ هذا الحقل</label>
                                <input v-model="form.website" type="text" tabindex="-1" autocomplete="off" />
                            </div>

                            <button type="submit" :disabled="busy">
                                <span>{{ busy ? 'جارٍ الإرسال…' : 'ارسال' }}</span>
                                <svg v-if="!busy" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <path d="M13 6l-6 6 6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <p v-if="error" class="err" role="alert">{{ error }}</p>
                        </form>

                
                    </div>
                </transition>

                <footer class="foot">
                    <Link href="/login">دخول المشرف</Link>
                </footer>
            </main>
        </div>
    </div>
</template>

<style scoped>
.page {
    min-height: 100vh;
    display: grid;
    place-items: center;
    padding: 32px 20px;
    background:
        radial-gradient(900px 480px at 82% -8%, var(--mint-tint), transparent 62%),
        radial-gradient(700px 420px at 8% 108%, rgba(89, 199, 73, 0.07), transparent 60%),
        var(--milky);
}
.shell {
    width: 100%;
    max-width: 940px;
    display: grid;
    grid-template-columns: 1.02fr 1fr;
    background: #fff;
    border: 1px solid var(--line);
    border-radius: 26px;
    overflow: hidden;
    box-shadow: 0 40px 90px -46px rgba(29, 36, 25, 0.42);
}

/* ===== اللوحة التعريفية ===== */
.brandside {
    position: relative;
    isolation: isolate;
    display: flex;
    flex-direction: column;
    gap: 26px;
    padding: 42px 40px;
    color: #fff;
    background:
        radial-gradient(520px 300px at 100% 0%, rgba(152, 37, 104, 0.55), transparent 70%),
        linear-gradient(160deg, #151631 0%, #1E2044 58%, #252859 100%);
    overflow: hidden;
}
.bs-top {
    display: flex;
    align-items: center;
    gap: 11px;
}
.badge-logo {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: #fff;
    display: grid;
    place-items: center;
    box-shadow: 0 6px 18px -8px rgba(0, 0, 0, 0.5);
    flex: none;
}
.badge-logo img {
    width: 30px;
    height: 30px;
    object-fit: contain;
    border-radius: 7px;
}
.firm {
    display: flex;
    flex-direction: column;
    font-weight: 700;
    font-size: 14.5px;
    line-height: 1.35;
}
.firm small {
    font-weight: 400;
    font-size: 11px;
    color: rgba(255, 255, 255, 0.72);
}
.bs-mid {
    margin-top: 6px;
}
.kicker {
    display: inline-block;
    font-size: 11.5px;
    font-weight: 700;
    color: #fff;
    background: rgba(255, 255, 255, 0.14);
    border: 1px solid rgba(255, 255, 255, 0.22);
    border-radius: 20px;
    padding: 4px 14px;
    margin-bottom: 16px;
    backdrop-filter: blur(2px);
}
h1 {
    font-family: 'Thmanyah Serif Display', serif;
    font-weight: 900;
    font-size: 33px;
    line-height: 1.28;
    color: #fff;
    margin: 0 0 15px;
}
.lead {
    font-size: 14.5px;
    line-height: 2;
    color: rgba(255, 255, 255, 0.86);
    margin: 0;
    max-width: 40ch;
}


.envelope {
    position: absolute;
    z-index: -1;
    inset-inline-start: -26px;
    bottom: -26px;
    width: 150px;
    color: rgba(255, 255, 255, 0.08);
}

/* ===== لوحة الانضمام ===== */
.joinside {
    display: flex;
    flex-direction: column;
    padding: 42px 40px 26px;
}
.joinside h2 {
    font-family: 'Thmanyah Serif Display', serif;
    font-weight: 700;
    font-size: 23px;
    color: var(--ink);
    margin: 0;
}
.sub {
    font-size: 14px;
    color: var(--mint-deep);
    font-weight: 700;
    margin: 7px 0 22px;
}
.form {
    display: flex;
    flex-direction: column;
    gap: 11px;
}
.field {
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--milky);
    border: 1.5px solid var(--line);
    border-radius: 13px;
    padding: 0 14px;
    transition: border-color 0.15s, box-shadow 0.15s;
}
.field:focus-within {
    border-color: var(--mint);
    box-shadow: 0 0 0 4px var(--mint-tint);
}
.field.bad {
    border-color: var(--coral);
}
.field svg {
    width: 19px;
    height: 19px;
    flex: none;
    color: var(--ink-faint);
}
.field:focus-within svg {
    color: var(--mint-dark);
}
.field input {
    flex: 1;
    width: 100%;
    font: inherit;
    font-size: 15px;
    color: var(--ink);
    background: transparent;
    border: 0;
    outline: none;
    padding: 14px 0;
}
.field input::placeholder {
    color: var(--ink-faint);
}
button[type='submit'] {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    cursor: pointer;
    font: inherit;
    font-size: 15px;
    font-weight: 700;
    color: #fff;
    background: linear-gradient(180deg, var(--mint) 0%, var(--mint-dark) 100%);
    border: 0;
    border-radius: 13px;
    padding: 14px 22px;
    margin-top: 4px;
    box-shadow: 0 12px 24px -12px rgba(62, 163, 48, 0.8);
    transition: transform 0.12s, box-shadow 0.15s, opacity 0.15s;
}
button[type='submit'] svg {
    width: 18px;
    height: 18px;
}
button[type='submit']:hover:not(:disabled) {
    transform: translateY(-1px);
    box-shadow: 0 16px 30px -12px rgba(62, 163, 48, 0.9);
}
button[type='submit']:disabled {
    opacity: 0.6;
    cursor: wait;
}
.err {
    font-size: 13px;
    color: var(--coral);
    margin: 2px 0 0;
}
.how {
    margin-top: auto;
    padding-top: 22px;
    display: flex;
    flex-direction: column;
    gap: 13px;
}
.step {
    display: flex;
    align-items: flex-start;
    gap: 11px;
}
.sn {
    width: 26px;
    height: 26px;
    flex: none;
    border-radius: 9px;
    background: var(--mint-tint);
    color: var(--mint-deep);
    border: 1px solid var(--mint-line);
    font-weight: 700;
    font-size: 13px;
    display: grid;
    place-items: center;
}
.step b {
    display: block;
    font-size: 13px;
    color: var(--ink);
}
.step > div span {
    font-size: 11.5px;
    color: var(--ink-faint);
    line-height: 1.5;
}

/* حالة النجاح */
.success {
    text-align: center;
    padding: 30px 10px 20px;
    margin: auto 0;
}
.success .check {
    width: 58px;
    height: 58px;
    margin: 0 auto 16px;
    border-radius: 50%;
    background: linear-gradient(180deg, var(--mint), var(--mint-dark));
    color: #fff;
    font-size: 30px;
    font-weight: 700;
    display: grid;
    place-items: center;
    box-shadow: 0 14px 30px -12px rgba(62, 163, 48, 0.8);
}
.success h2 {
    font-family: 'Thmanyah Serif Display', serif;
    font-size: 22px;
    margin: 0 0 10px;
}
.success p {
    font-size: 14px;
    line-height: 1.95;
    color: var(--ink-soft);
    max-width: 34ch;
    margin: 0 auto;
}

.foot {
    margin-top: 20px;
    padding-top: 14px;
    border-top: 1px solid var(--line-soft);
    text-align: center;
    font-size: 12.5px;
}
.foot a {
    color: var(--ink-faint);
    text-decoration: none;
}
.foot a:hover {
    color: var(--mint-deep);
}

/* honeypot: مخفيّ بصرياً بتقنية القصّ لا بإزاحة سالبة ضخمة — الإزاحة كانت
   تمدّد عرض الصفحة وتُحدث شريط تمرير أفقياً. يبقى في DOM ليملأه الآليّ. */
.hp {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}
.sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}
.swap-enter-active,
.swap-leave-active {
    transition: opacity 0.22s ease, transform 0.22s ease;
}
.swap-enter-from {
    opacity: 0;
    transform: translateY(8px);
}
.swap-leave-to {
    opacity: 0;
    transform: translateY(-8px);
}

/* ===== محمول ===== */
@media (max-width: 760px) {
    .shell {
        grid-template-columns: 1fr;
        max-width: 460px;
    }
    .brandside {
        padding: 32px 30px;
        gap: 20px;
    }
    h1 {
        font-size: 27px;
    }
    .lead {
        font-size: 13.5px;
        line-height: 1.9;
    }
    .envelope {
        display: none;
    }
    .joinside {
        padding: 30px 30px 22px;
    }
}
</style>
