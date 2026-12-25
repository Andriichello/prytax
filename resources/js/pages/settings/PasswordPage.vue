<script setup lang="ts">
import { ref } from 'vue';
import SubScreen from '@/components/layout/SubScreen.vue';
import ChangePasswordForm from '@/components/settings/ChangePasswordForm.vue';
import { t } from '@/i18n';

/**
 * Змінити пароль: the signed-in user's own, with the current one, from Ще and from their row of Користувачі.
 */
const changed = ref(false);
</script>

<template>
    <SubScreen :title="t('shell.changePassword.change')" :back="{ name: 'more' }">
        <div class="flex w-full max-w-120 flex-col gap-4">
            <p v-if="changed" class="m-0 rounded-card bg-positive-soft p-4 text-14 leading-normal" role="status">{{ t('shell.changePassword.changed') }}</p>
            <p v-else class="m-0 text-14 leading-normal text-ink-3">{{ t('shell.changePassword.hint') }}</p>
            <ChangePasswordForm @changed="changed = true" />
        </div>
    </SubScreen>
</template>
