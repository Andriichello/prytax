<script setup lang="ts">
import { ref } from 'vue';
import { api } from '@/api/client';
import TextField from '@/components/form/TextField.vue';
import PrimaryButton from '@/components/ui/PrimaryButton.vue';
import { t } from '@/i18n';
import { errorMessage, fieldError } from '@/utils/errors';

/**
 * A new password of the signed-in user, who knows the current one (`POST auth/change-password`): this session goes on,
 * and the user's other ones end. Emits `changed`.
 */
const emit = defineEmits<{ changed: [] }>();

const current = ref('');
const password = ref('');
const confirmation = ref('');
const busy = ref(false);
const error = ref<unknown>(null);

async function submit(): Promise<void> {
    busy.value = true;
    error.value = null;

    try {
        await api.post('auth/change-password', {
            current_password: current.value,
            password: password.value,
            password_confirmation: confirmation.value,
        });
        current.value = password.value = confirmation.value = '';
        emit('changed');
    } catch (caught) {
        error.value = caught;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <form class="flex flex-col gap-4" novalidate @submit.prevent="submit">
        <TextField
            v-model="current"
            :label="t('shell.changePassword.currentPassword')"
            type="password"
            autocomplete="current-password"
            required
            :error="fieldError(error, 'current_password')"
        />
        <TextField
            v-model="password"
            :label="t('shell.resetPassword.newPassword')"
            type="password"
            autocomplete="new-password"
            required
            :error="fieldError(error, 'password')"
        />
        <TextField
            v-model="confirmation"
            :label="t('shell.changePassword.confirmNewPassword')"
            type="password"
            autocomplete="new-password"
            required
        />
        <p v-if="error && !fieldError(error, 'current_password') && !fieldError(error, 'password')" class="m-0 text-14 text-negative" role="alert">
            {{ errorMessage(error) }}
        </p>
        <PrimaryButton type="submit" :busy="busy" class="mt-2">{{ t('shell.resetPassword.savePassword') }}</PrimaryButton>
    </form>
</template>
