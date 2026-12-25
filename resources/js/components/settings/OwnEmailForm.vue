<script setup lang="ts">
import { ref } from 'vue';
import TextField from '@/components/form/TextField.vue';
import PrimaryButton from '@/components/ui/PrimaryButton.vue';
import { useSession } from '@/composables/useSession';
import { t } from '@/i18n';
import { errorMessage, fieldError } from '@/utils/errors';
import { isMadeUpEmail } from '@/utils/users';

/**
 * The e-mail, which the owner of one person's installation signs in with once someone else works there too (builds.md
 * §1.4): empty while it's the made-up one. Without it nobody is invited, or the owner couldn't sign in. Emits `saved`.
 */
const { submitLabel = undefined } = defineProps<{ submitLabel?: string }>();
const emit = defineEmits<{ saved: [] }>();

const { user, changeEmail } = useSession();

const current = user.value?.email ?? '';
const email = ref(isMadeUpEmail(current) ? '' : current);
const busy = ref(false);
const error = ref<unknown>(null);

async function submit(): Promise<void> {
    busy.value = true;
    error.value = null;

    try {
        await changeEmail(email.value.trim());
        emit('saved');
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
            v-model="email"
            :label="t('settings.users.ownEmail')"
            :hint="t('settings.users.ownEmailHint')"
            type="email"
            autocomplete="email"
            required
            :error="fieldError(error, 'email')"
        />
        <p v-if="error && !fieldError(error, 'email')" class="m-0 text-14 text-negative" role="alert">{{ errorMessage(error) }}</p>
        <PrimaryButton type="submit" :busy="busy" :disabled="!email.trim() || email.trim() === user?.email">{{ submitLabel ?? t('core.common.save') }}</PrimaryButton>
    </form>
</template>
