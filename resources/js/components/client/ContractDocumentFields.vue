<script setup lang="ts">
import { computed, ref } from 'vue';
import type { InvoiceDateFormat, InvoiceLocale, Profile } from '@/api/types';
import type { ContractForm } from '@/components/client/ContractFormModel';
import SelectField from '@/components/form/SelectField.vue';
import SwitchCard from '@/components/form/SwitchCard.vue';
import { t } from '@/i18n';
import { documentDate, INVOICE_DATE_FORMATS } from '@/utils/invoiceDocument';
import { FILE_NAME_MAX_LENGTH, FILE_NAME_PLACEHOLDERS, type FileNamePlaceholder, fileNameValues, invoiceFileName } from '@/utils/invoiceFileName';

/**
 * The invoices' file and dates of a contract: the template of their PDFs' name with its placeholder chips and the
 * name it gives the next invoice, the format of the dates they print, each offered as the date it writes in the
 * invoices' language, and whether the period prints on two lines (the default) or on one, as it would read.
 */
const { errors = {}, locale = 'en', profile = null, abbreviation = 'BL' } = defineProps<{
    errors?: Partial<Record<'invoice_file_name' | 'invoice_date_format', string>>;
    /** The language of the client's invoices, which the names and dates are written in. */
    locale?: InvoiceLocale;
    profile?: Pick<Profile, 'full_name' | 'full_name_en'> | null;
    /** The client's abbreviation, which the example's number starts with. */
    abbreviation?: string;
}>();

const form = defineModel<ContractForm>({ required: true });

/** The date the examples are written for: the date formats', and the issue date of the file name's example. */
const SAMPLE_DATE = '2025-02-18';

/** The last day of the period of the file name's example, which its year and month come from. */
const SAMPLE_PERIOD_END = '2025-01-31';

const input = ref<HTMLInputElement | null>(null);

/** A placeholder as it is typed: `{year}`. */
const token = (name: FileNamePlaceholder): string => `{${name}}`;

/** What a placeholder is: «Рік дати інвойсу, 2025». */
function placeholderName(name: FileNamePlaceholder): string {
    switch (name) {
        case 'name':
            return t('clients.contract.fileNamePlaceholders.name');
        case 'surname':
            return t('clients.contract.fileNamePlaceholders.surname');
        case 'year':
            return t('clients.contract.fileNamePlaceholders.year');
        case 'year_xx':
            return t('clients.contract.fileNamePlaceholders.yearShort');
        case 'month':
            return t('clients.contract.fileNamePlaceholders.month');
        case 'month_xx':
            return t('clients.contract.fileNamePlaceholders.monthTwoDigits');
        case 'date':
            return t('clients.contract.fileNamePlaceholders.date');
        case 'date_xx':
            return t('clients.contract.fileNamePlaceholders.dateTwoDigits');
        default:
            return t('clients.contract.fileNamePlaceholders.number');
    }
}

function insertToken(name: FileNamePlaceholder): void {
    const element = input.value;
    const start = element?.selectionStart ?? form.value.invoice_file_name.length;
    const end = element?.selectionEnd ?? start;

    form.value.invoice_file_name = form.value.invoice_file_name.slice(0, start) + token(name) + form.value.invoice_file_name.slice(end);
}

/** The example's number, as the default numbering would give it on the date. */
const sampleNumber = computed(() => `${abbreviation}-${SAMPLE_DATE}-1`);

const fileName = computed(() => invoiceFileName(form.value.invoice_file_name, fileNameValues(profile, locale, SAMPLE_PERIOD_END, SAMPLE_DATE, sampleNumber.value)));

/** The period as the invoices print it: «1 Feb 2025 –» above «28 Feb 2025», or on one line. */
const periodExample = computed(() => {
    const start = documentDate('2025-02-01', locale, form.value.invoice_date_format);
    const end = documentDate('2025-02-28', locale, form.value.invoice_date_format);

    return form.value.invoice_period_wrapped
        ? t('clients.contract.periodTwoLines', { start, end })
        : t('clients.contract.periodOneLine', { start, end });
});

const dateFormat = computed({
    get: () => form.value.invoice_date_format || 'written',
    set: (value: InvoiceDateFormat | null) => {
        form.value.invoice_date_format = value ?? 'written';
    },
});
const dateFormats = computed(() => INVOICE_DATE_FORMATS.map((format) => ({
    value: format,
    label: format === 'written'
        ? t('clients.contract.dateFormatWritten', { example: documentDate(SAMPLE_DATE, locale, format) })
        : documentDate(SAMPLE_DATE, locale, format),
})));
</script>

<template>
    <div class="flex flex-col gap-1.5">
        <label for="contract-file-name" class="text-13 font-medium text-ink-2">{{ t('clients.contract.fileName') }}</label>
        <input
            id="contract-file-name"
            ref="input"
            v-model="form.invoice_file_name"
            type="text"
            autocomplete="off"
            spellcheck="false"
            :maxlength="FILE_NAME_MAX_LENGTH"
            :placeholder="'{surname}_{name}_Invoice_{year}_{month}'"
            class="num min-h-13 rounded-control border bg-surface px-3.5 text-15"
            :class="errors.invoice_file_name ? 'border-negative' : 'border-line-input'"
        >
        <span v-if="errors.invoice_file_name" class="text-12 text-negative">{{ errors.invoice_file_name }}</span>
        <span v-else class="text-12 leading-[1.45] text-ink-3">{{ t('clients.contract.fileNameHint') }}</span>
        <div class="flex flex-wrap gap-2">
            <button
                v-for="name in FILE_NAME_PLACEHOLDERS"
                :key="name"
                type="button"
                class="num flex min-h-10 items-center rounded-control border border-line-input bg-surface px-3 text-14"
                :title="placeholderName(name)"
                @click="insertToken(name)"
            >
                {{ token(name) }}
            </button>
        </div>
        <div class="flex flex-col gap-1 rounded-control bg-muted px-3.5 py-3">
            <span class="text-12 text-ink-3">{{ t('clients.contract.fileNameExample', { end: documentDate(SAMPLE_PERIOD_END, locale), date: documentDate(SAMPLE_DATE, locale) }) }}</span>
            <span class="num text-15 leading-[1.45] break-all">{{ fileName }}</span>
        </div>
    </div>
    <SelectField v-model="dateFormat" :label="t('clients.contract.dateFormat')" :options="dateFormats" :hint="t('clients.contract.dateFormatHint')" :error="errors.invoice_date_format" />
    <SwitchCard v-model="form.invoice_period_wrapped" :title="t('clients.contract.periodWrapped')" :sub="periodExample" />
</template>
