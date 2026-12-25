<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, fetchCsrfCookie } from '@/api/client';
import TextField from '@/components/form/TextField.vue';
import PrimaryButton from '@/components/ui/PrimaryButton.vue';
import AuthLayout from '@/components/layout/AuthLayout.vue';
import Translated from '@/components/ui/Translated.vue';
import { useDesktopApp } from '@/composables/useDesktopApp';
import { useSession } from '@/composables/useSession';
import { t } from '@/i18n';
import { errorMessage, fieldError } from '@/utils/errors';

/**
 * "Забули пароль?": e-mail a link to the reset page. The answer is the same whether the address has an account or not.
 * One person's installation (builds.md §1.4) sets the owner's new password here instead, with their recovery code or the
 * installation's key, and signs in; with more users it leads to Користувачі, which tells the e-mail that Вхід asks for
 * now. The others get the link there, where e-mails are delivered.
 */
const route = useRoute();
const router = useRouter();
const { registrationStatus, resetWithRecovery } = useSession();
const { environment } = useDesktopApp();

/** One person's installation: the owner's recovery code (or the key) sets the password. */
const single = ref(false);
/** With one user, whom the password alone signs in, there's no one else to tell apart. */
const passwordOnly = ref(false);
const sendsMail = ref(true);
const recovery = ref(false);
const secret = ref('');
const password = ref('');
const confirmation = ref('');

onMounted(async () => {
    const [status, installation] = await Promise.all([registrationStatus().catch(() => null), environment()]);

    single.value = recovery.value = installation?.single_organization ?? status?.single_organization ?? false;
    passwordOnly.value = status?.password_only ?? false;
    sendsMail.value = installation?.sends_mail ?? true;
});

async function recover(): Promise<void> {
    busy.value = true;
    error.value = null;

    try {
        await resetWithRecovery(secret.value.trim(), password.value, confirmation.value);
        await router.replace(passwordOnly.value ? '/' : { name: 'users', query: { recovered: '' } });
    } catch (caught) {
        error.value = caught;
    } finally {
        busy.value = false;
    }
}

const email = ref(typeof route.query.email === 'string' ? route.query.email : '');
const busy = ref(false);
const sent = ref(false);
const error = ref<unknown>(null);

async function submit(): Promise<void> {
    busy.value = true;
    error.value = null;

    try {
        await fetchCsrfCookie();
        await api.post('auth/forgot-password', { email: email.value.trim() });
        sent.value = true;
    } catch (caught) {
        error.value = caught;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AuthLayout>
        <div v-if="sent" class="flex flex-col gap-4">
            <h1 class="m-0 text-22 font-semibold">{{ t('shell.forgotPassword.checkEmail') }}</h1>
            <p class="m-0 text-15 leading-normal text-ink-2">
                <Translated :text="t('shell.forgotPassword.sent')">
                    <template #email><span class="font-medium text-ink">{{ email }}</span></template>
                </Translated>
            </p>
            <RouterLink :to="{ name: 'login' }" class="flex min-h-11 items-center text-15 font-medium no-underline">
                {{ t('shell.forgotPassword.backToSignIn') }}
            </RouterLink>
        </div>

        <form v-else-if="recovery" class="flex flex-col gap-4" novalidate @submit.prevent="recover">
            <h1 class="m-0 text-22 font-semibold">{{ t('shell.forgotPassword.recoveryTitle') }}</h1>
            <p class="m-0 text-15 leading-normal text-ink-2">{{ passwordOnly ? t('shell.forgotPassword.recoveryHint') : t('shell.forgotPassword.ownerRecoveryHint') }}</p>
            <TextField
                v-model="secret"
                :label="t('shell.forgotPassword.secret')"
                :hint="t('shell.forgotPassword.secretHint')"
                autocomplete="off"
                required
                :error="fieldError(error, 'secret')"
            />
            <TextField
                v-model="password"
                :label="t('shell.resetPassword.newPassword')"
                type="password"
                autocomplete="new-password"
                required
                :error="fieldError(error, 'password')"
            />
            <TextField v-model="confirmation" :label="t('shell.resetPassword.confirmPassword')" type="password" autocomplete="new-password" required />
            <p v-if="error && !fieldError(error, 'secret') && !fieldError(error, 'password')" class="m-0 text-14 text-negative" role="alert">
                {{ errorMessage(error) }}
            </p>
            <PrimaryButton type="submit" :busy="busy" class="mt-2">{{ t('shell.forgotPassword.setPassword') }}</PrimaryButton>
            <template v-if="!passwordOnly">
                <button v-if="sendsMail" type="button" class="flex min-h-11 items-center justify-center text-15 font-medium text-accent" @click="recovery = false">
                    {{ t('shell.forgotPassword.byEmail') }}
                </button>
                <p v-else class="m-0 text-center text-14 leading-normal text-ink-3">{{ t('shell.forgotPassword.notOwner') }}</p>
            </template>
            <RouterLink :to="{ name: 'login' }" class="flex min-h-11 items-center justify-center text-15 font-medium no-underline">
                {{ t('shell.forgotPassword.backToSignIn') }}
            </RouterLink>
        </form>

        <form v-else class="flex flex-col gap-4" novalidate @submit.prevent="submit">
            <h1 class="m-0 text-22 font-semibold">{{ t('shell.forgotPassword.title') }}</h1>
            <p class="m-0 text-15 leading-normal text-ink-2">{{ t('shell.forgotPassword.hint') }}</p>
            <TextField
                v-model="email"
                :label="t('shell.login.email')"
                type="email"
                autocomplete="username"
                required
                :error="fieldError(error, 'email')"
            />
            <p v-if="error && !fieldError(error, 'email')" class="m-0 text-14 text-negative" role="alert">
                {{ errorMessage(error) }}
            </p>
            <PrimaryButton type="submit" :busy="busy" class="mt-2">{{ t('shell.forgotPassword.sendLink') }}</PrimaryButton>
            <button v-if="single" type="button" class="flex min-h-11 items-center justify-center text-15 font-medium text-accent" @click="recovery = true">
                {{ t('shell.forgotPassword.byCode') }}
            </button>
            <RouterLink :to="{ name: 'login' }" class="flex min-h-11 items-center justify-center text-15 font-medium no-underline">
                {{ t('shell.forgotPassword.backToSignIn') }}
            </RouterLink>
        </form>
    </AuthLayout>
</template>
