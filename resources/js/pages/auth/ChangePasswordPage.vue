<script setup lang="ts">
import { useRoute, useRouter } from 'vue-router';
import AuthLayout from '@/components/layout/AuthLayout.vue';
import ChangePasswordForm from '@/components/settings/ChangePasswordForm.vue';
import { useSession } from '@/composables/useSession';
import { t } from '@/i18n';

/**
 * A new password, when someone else set the current one (api-core's required password update): until it is changed,
 * the API refuses every other request, so the app sends the person here first. Anyone else changes theirs on
 * «Змінити пароль» of Ще (`PasswordPage`).
 */
const route = useRoute();
const router = useRouter();
const { user, load, signOut } = useSession();

async function proceed(): Promise<void> {
    await load(true);

    await router.replace(typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/');
}

async function leave(): Promise<void> {
    await signOut();
    await router.replace({ name: 'login' });
}
</script>

<template>
    <AuthLayout>
        <div class="flex flex-col gap-4">
            <h1 class="m-0 text-22 font-semibold">{{ t('shell.changePassword.title') }}</h1>
            <p class="m-0 text-15 leading-normal text-ink-2">
                {{ t('shell.changePassword.explained', { email: user?.email ?? '' }) }}
            </p>
            <ChangePasswordForm @changed="proceed" />
            <button type="button" class="flex min-h-11 items-center self-center text-15 font-medium text-accent" @click="leave">{{ t('shell.more.signOut') }}</button>
        </div>
    </AuthLayout>
</template>
