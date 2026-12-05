<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const user = usePage().props.auth.user;

const form = useForm({
    name: user.name,
    email: user.email,
});
</script>

<template>
    <form @submit.prevent="form.patch(route('profile.update'))">
        <div class="frow">
            <div>
                <label for="name">الاسم</label>
                <input
                    id="name"
                    type="text"
                    v-model="form.name"
                    required
                    autofocus
                    autocomplete="name"
                />
                <span v-if="form.errors.name" class="err">{{ form.errors.name }}</span>
            </div>

            <div>
                <label for="email">البريد الإلكتروني</label>
                <input
                    id="email"
                    type="email"
                    v-model="form.email"
                    required
                    autocomplete="username"
                />
                <span v-if="form.errors.email" class="err">{{ form.errors.email }}</span>
            </div>
        </div>

        <div v-if="mustVerifyEmail && user.email_verified_at === null" class="verify-note">
            <p>
                بريدك الإلكتروني غير مُوثَّق.
                <Link
                    :href="route('verification.send')"
                    method="post"
                    as="button"
                    class="link-btn"
                >
                    اضغط هنا لإعادة إرسال رسالة التوثيق.
                </Link>
            </p>

            <div
                v-show="status === 'verification-link-sent'"
                class="ok-note"
            >
                أُرسل رابط توثيق جديد إلى بريدك الإلكتروني.
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn" :disabled="form.processing" :aria-busy="form.processing">حفظ</button>

            <Transition
                enter-active-class="transition ease-in-out"
                enter-from-class="opacity-0"
                leave-active-class="transition ease-in-out"
                leave-to-class="opacity-0"
            >
                <p v-if="form.recentlySuccessful" class="saved-note">تم الحفظ.</p>
            </Transition>
        </div>
    </form>
</template>

<style scoped>
.err{display:block;font-size:11px;font-weight:700;color:var(--coral);margin-top:4px}
.form-actions{display:flex;align-items:center;gap:14px;margin-top:6px}
.saved-note{font-size:12px;color:var(--ink-faint)}
.verify-note{font-size:12px;color:var(--ink-soft);margin-bottom:14px;line-height:1.7}
.link-btn{background:none;border:0;color:var(--mint-dark);text-decoration:underline;cursor:pointer;font:inherit;padding:0}
.ok-note{font-size:12px;font-weight:700;color:var(--mint-deep);margin-top:6px}
</style>
