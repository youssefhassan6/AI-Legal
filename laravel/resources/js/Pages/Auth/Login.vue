<script setup>
import { Head, useForm } from '@inertiajs/vue3';

defineProps({
    status: { type: String },
});

const form = useForm({
    email: '',
    password: '',
    remember: true,
});

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="تسجيل الدخول" />

    <div class="login-page">
        <div class="login-card">
            <img class="logo-mark" src="/images/logo-zco.jpeg" alt="الزمخشري ومشاركوه" />
            <h1>لوحة تحكم المحاكاة القانونية</h1>
            <p class="sub">تسجيل دخول المشرف</p>

            <div v-if="status" class="status">{{ status }}</div>

            <form @submit.prevent="submit">
                <label>البريد الإلكتروني</label>
                <input
                    v-model="form.email"
                    type="email"
                    required
                    autofocus
                    autocomplete="username"
                />
                <div v-if="form.errors.email" class="err">{{ form.errors.email }}</div>

                <label>كلمة المرور</label>
                <input
                    v-model="form.password"
                    type="password"
                    required
                    autocomplete="current-password"
                />
                <div v-if="form.errors.password" class="err">{{ form.errors.password }}</div>

                <button type="submit" :disabled="form.processing">
                    {{ form.processing ? 'جارٍ الدخول...' : 'دخول' }}
                </button>
            </form>
        </div>
    </div>
</template>

<style scoped>
.login-page{
    min-height:100vh;display:flex;align-items:center;justify-content:center;
    background:var(--milky);padding:24px;
}
.login-card{
    width:min(400px,100%);background:#fff;
    border:1px solid var(--line);border-radius:20px;
    padding:36px 32px;text-align:center;
    box-shadow:0 20px 60px -24px rgba(30,32,68,.18);
}
.logo-mark{
    height:60px;width:auto;max-width:200px;margin:0 auto 14px;object-fit:contain;
}
h1{font-family:'Thmanyah Serif Display',serif;font-weight:900;font-size:20px;line-height:1.4}
.sub{font-size:12.5px;color:var(--ink-faint);margin-bottom:22px}
.status{font-size:13px;color:var(--mint-deep);background:var(--mint-tint);border-radius:10px;padding:8px;margin-bottom:12px}
form{text-align:right}
label{display:block;font-size:12px;font-weight:700;color:var(--ink-soft);margin:12px 0 5px}
input{
    width:100%;font-size:14px;color:var(--ink);
    background:var(--milky);border:1.5px solid var(--line);border-radius:11px;
    padding:10px 14px;outline:none;transition:border-color .15s;
}
input:focus{border-color:var(--mint)}
.err{font-size:12px;color:var(--coral);margin-top:5px}
button{
    width:100%;margin-top:22px;cursor:pointer;
    font-size:14.5px;font-weight:700;color:#fff;
    background:var(--mint);border:0;border-radius:12px;padding:12px;
    transition:.15s;
}
button:hover:not(:disabled){background:var(--mint-dark)}
button:disabled{opacity:.6;cursor:wait}
</style>
