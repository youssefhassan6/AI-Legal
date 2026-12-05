<script setup>
import { useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';

const arming = ref(false);
const passwordInput = ref(null);

const form = useForm({
    password: '',
});

const armDeletion = () => {
    arming.value = true;
    nextTick(() => passwordInput.value?.focus());
};

const deleteUser = () => {
    form.delete(route('profile.destroy'), {
        preserveScroll: true,
        onSuccess: () => cancel(),
        onError: () => passwordInput.value?.focus(),
        onFinish: () => form.reset(),
    });
};

const cancel = () => {
    arming.value = false;
    form.clearErrors();
    form.reset();
};
</script>

<template>
    <div>
        <p class="danger-note">
            عند حذف حسابك، تُحذف جميع بياناته ومواردها نهائياً. نزّل أي بيانات ترغب
            بالاحتفاظ بها قبل المتابعة.
        </p>

        <button v-if="!arming" class="btn danger" @click="armDeletion">حذف الحساب</button>

        <div v-else class="confirm-box">
            <label for="delete-password">أدخل كلمة المرور لتأكيد الحذف النهائي</label>
            <input
                id="delete-password"
                ref="passwordInput"
                v-model="form.password"
                type="password"
                placeholder="كلمة المرور"
                autocomplete="current-password"
                @keyup.enter="deleteUser"
            />
            <span v-if="form.errors.password" class="err">{{ form.errors.password }}</span>

            <div class="confirm-actions">
                <button
                    class="btn danger arm"
                    :disabled="form.processing"
                    :aria-busy="form.processing"
                    @click="deleteUser"
                >
                    تأكيد الحذف النهائي
                </button>
                <button class="btn ghost" @click="cancel">إلغاء</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.danger-note{font-size:12px;color:var(--ink-soft);line-height:1.7;margin-bottom:14px}
.confirm-box{background:var(--milky);border:1.5px solid rgba(224,95,78,.35);border-radius:12px;padding:13px 15px}
.confirm-actions{display:flex;gap:10px;margin-top:12px}
.err{display:block;font-size:11px;font-weight:700;color:var(--coral);margin-top:4px}
</style>
