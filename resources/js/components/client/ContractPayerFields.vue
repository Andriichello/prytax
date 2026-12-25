<script setup lang="ts">
import { computed } from 'vue';
import type { ContractForm } from '@/components/client/ContractFormModel';
import SelectField from '@/components/form/SelectField.vue';
import TextAreaField from '@/components/form/TextAreaField.vue';
import TextField from '@/components/form/TextField.vue';
import { locale, t } from '@/i18n';
import { COMMON_COUNTRIES, countryName } from '@/utils/clients';

/**
 * The company, which pays the contract's invoices instead of the client (an agency, say): its legal name and, once
 * it has one, the Ukrainian name, the country, the address, the tax numbers and the e-mail, which its invoices print
 * instead of the client's. Without a name the invoices are billed to the client.
 */
type PayerField = 'payer_name' | 'payer_name_uk' | 'payer_country' | 'payer_tax_id' | 'payer_vat_number' | 'payer_email';

const { errors = {} } = defineProps<{ errors?: Partial<Record<PayerField, string>> }>();

const form = defineModel<ContractForm>({ required: true });

const hasPayer = computed(() => form.value.payer_name.trim() !== '');

const countries = computed(() => {
    const codes = COMMON_COUNTRIES.includes(form.value.payer_country) || !form.value.payer_country
        ? COMMON_COUNTRIES
        : [form.value.payer_country, ...COMMON_COUNTRIES];

    return codes
        .map((code) => ({ value: code, label: `${countryName(code)} · ${code}` }))
        .sort((a, b) => a.label.localeCompare(b.label, locale.value));
});

const country = computed({
    get: () => form.value.payer_country || null,
    set: (value: string | null) => {
        form.value.payer_country = value ?? '';
    },
});
</script>

<template>
    <TextField
        v-model="form.payer_name"
        :label="t('clients.contract.payerName')"
        :placeholder="t('core.common.optional')"
        :hint="t('clients.contract.payerNameHint')"
        :error="errors.payer_name"
    />
    <template v-if="hasPayer">
        <TextField
            v-model="form.payer_name_uk"
            :label="t('clients.form.legalNameUk')"
            :placeholder="t('core.common.optional')"
            :hint="t('clients.form.legalNameUkHint')"
            :error="errors.payer_name_uk"
        />
        <SelectField v-model="country" :label="t('clients.form.country')" :options="countries" clearable :placeholder="t('core.common.optional')" :error="errors.payer_country" />
        <TextAreaField
            v-model="form.payer_address"
            :label="t('core.common.address')"
            :rows="4"
            autogrow
            :maxlength="1000"
            :placeholder="t('core.common.example', { value: '1 Canada Square\nLondon E14 5AB\nUnited Kingdom' })"
            :hint="t('clients.form.addressHint')"
        />
        <div class="grid grid-cols-2 gap-2.5">
            <TextField v-model="form.payer_tax_id" :label="t('clients.detail.taxNumber')" class="num" :placeholder="t('core.common.optional')" :error="errors.payer_tax_id" />
            <TextField v-model="form.payer_vat_number" label="VAT" class="num" :placeholder="t('core.common.optional')" :error="errors.payer_vat_number" />
        </div>
        <TextField v-model="form.payer_email" :label="t('clients.detail.invoiceEmail')" type="email" :error="errors.payer_email" />
    </template>
</template>
