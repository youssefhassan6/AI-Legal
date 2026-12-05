<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const passwordInput = ref(null);
const currentPasswordInput = ref(null);

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const updatePassword = () => {
    form.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: () => {
            if (form.errors.password) {
                form.reset('password', 'password_confirmation');
                passwordInput.value.focus();
            }
            if (form.errors.current_password) {
                form.reset('current_password');
                currentPasswordInput.value.focus();
            }
        },
    });
};
</script>

<template>
    <form @submit.prevent="updatePassword">
        <div class="fgroup">
            <label for="current_password">كلمة المرور الحالية</label>
            <input
                id="current_password"
                ref="currentPasswordInput"
                v-model="form.current_password"
                type="password"
                autocomplete="current-password"
            />
            <span v-if="form.errors.current_password" class="err">{{ form.errors.current_password }}</span>
        </div>

        <div class="fgroup">
            <label for="password">كلمة المرور الجديدة</label>
            <input
                id="password"
                ref="passwordInput"
                v-model="form.password"
                type="password"
                autocomplete="new-password"
            />
            <span v-if="form.errors.password" class="err">{{ form.errors.password }}</span>
        </div>

        <div class="fgroup">
            <label for="password_confirmation">تأكيد كلمة المرور</label>
            <input
                id="password_confirmation"
                v-model="form.password_confirmation"
                type="password"
                autocomplete="new-password"
            />
            <span v-if="form.errors.password_confirmation" class="err">{{ form.errors.password_confirmation }}</span>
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
</style>
