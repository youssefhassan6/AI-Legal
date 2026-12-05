<script setup>
import DeleteUserForm from './Partials/DeleteUserForm.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});
</script>

<template>
    <Head title="الملف الشخصي" />

    <div class="wrap">
        <!-- header -->
        <div class="top">
            <img class="logo-mark" src="/images/logo-zco.jpeg" alt="الزمخشري ومشاركوه" />
            <div>
                <h1>الملف الشخصي</h1>
                <p>إدارة معلومات حسابك وكلمة المرور</p>
            </div>
            <div class="spacer"></div>
            <Link class="btn ghost" :href="route('dashboard')">العودة إلى لوحة التحكم</Link>
        </div>

        <div class="grid">
            <!-- معلومات الحساب -->
            <div class="card full">
                <div class="card-h"><span class="cd"></span><h2>معلومات الحساب</h2>
                    <span class="hint">الاسم والبريد الإلكتروني</span></div>
                <div class="card-b">
                    <UpdateProfileInformationForm
                        :must-verify-email="mustVerifyEmail"
                        :status="status"
                    />
                </div>
            </div>

            <!-- كلمة المرور -->
            <div class="card">
                <div class="card-h"><span class="cd"></span><h2>كلمة المرور</h2>
                    <span class="hint">استخدم كلمة مرور طويلة وعشوائية</span></div>
                <div class="card-b">
                    <UpdatePasswordForm />
                </div>
            </div>

            <!-- حذف الحساب -->
            <div class="card">
                <div class="card-h"><span class="cd"></span><h2>حذف الحساب</h2>
                    <span class="hint">إجراء نهائي لا يمكن التراجع عنه</span></div>
                <div class="card-b">
                    <DeleteUserForm />
                </div>
            </div>
        </div>
    </div>
</template>
