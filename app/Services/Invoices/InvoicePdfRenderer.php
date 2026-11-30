<?php

namespace PryTax\Services\Invoices;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfWrapper;
use Core\Models\File;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\Log;
use PryTax\Enums\InvoiceStyle;
use PryTax\Helpers\DocumentDate;
use PryTax\Helpers\MoneyFormatter;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Accounts\InvoiceRequisites;
use PryTax\Services\Pdf\PdfFonts;

/**
 * Class InvoicePdfRenderer.
 *
 * Renders an invoice's PDF from its snapshot only, never from live relations, in the money format, which the snapshot
 * keeps (design.md §4, §10), with dompdf and its bundled DejaVu fonts for Cyrillic. Each generated file records its
 * template, so old invoices keep rendering after the template changes: a snapshot of version 1 renders with template
 * v1 as it always did; a newer one with v3 (docs/specs/invoice.md), in the snapshot's language and style, whose texts,
 * classes, column widths and decoration InvoiceDocument carries. Version 2 snapshots never left development; they
 * render with v3 as `outlined`, their footer note as another note. The language is passed to every translation, never
 * set on the application. Every page is numbered at its bottom right, once dompdf knows how many there are.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Services\Invoices
 */
class InvoicePdfRenderer
{
    /**
     * Template of the new renders, which is recorded with each generated file.
     *
     * @var string
     */
    public const string TEMPLATE_VERSION = 'v3';

    /**
     * Views of the templates by their versions.
     *
     * @var array<string, string>
     */
    public const array TEMPLATES = [
        'v1' => 'pdf.invoice.v1',
        'v3' => 'pdf.invoice.v3',
    ];

    /**
     * Ratio of a font's height, by which dompdf sizes a line, from template v3 on: one, at which a line of DejaVu
     * (ascender 928, descender 236 of 1000) is as high as its `line-height`, as in browsers. dompdf's default (1.1)
     * makes it 1.28 times higher; template v1 keeps it.
     *
     * @var float
     */
    public const float FONT_HEIGHT_RATIO = 1000 / 1164;

    /**
     * Font metrics of dompdf, which measure the columns' texts.
     *
     * @var FontMetrics|null
     */
    protected ?FontMetrics $metrics = null;

    /**
     * InvoicePdfRenderer constructor.
     *
     * @param PdfFonts $fonts
     */
    public function __construct(protected PdfFonts $fonts, protected InvoiceFileNamer $fileNames) {}

    /**
     * Render the PDF of the frozen invoice with the template, or else the one, which its snapshot and file take; a
     * draft's preview is marked as a draft across every page (template v3 on).
     *
     * @param Invoice $invoice
     * @param string|null $template
     * @param bool $draft
     *
     * @return string
     */
    public function render(Invoice $invoice, ?string $template = null, bool $draft = false): string
    {
        $template ??= $this->templateFor($invoice);

        if ($template === 'v1') {
            return $this->pdf($this->html($invoice, 'v1'))->output();
        }

        $document = $this->document($invoice->snapshot ?? [], $this->signature($invoice, $invoice->snapshot ?? []));
        $pdf = $this->pdf($this->documentHtml($document, $draft))->setOption('fontHeightRatio', self::FONT_HEIGHT_RATIO);

        $pdf->render();
        $this->numberPages($pdf->getDomPDF()->getCanvas(), $document);

        return $pdf->output();
    }

    /**
     * Render the HTML of the frozen invoice's PDF with the template, or else the one, which its snapshot and file
     * take; a draft's preview is marked as a draft (template v3 on).
     *
     * @param Invoice $invoice
     * @param string|null $template
     * @param bool $draft
     *
     * @return string
     */
    public function html(Invoice $invoice, ?string $template = null, bool $draft = false): string
    {
        $snapshot = $invoice->snapshot ?? [];
        $template ??= $this->templateFor($invoice);
        $signature = $this->signature($invoice, $snapshot);

        if ($template === 'v1') {
            return view(self::TEMPLATES['v1'], [
                'snapshot' => $snapshot,
                'money' => MoneyFormatter::of($snapshot['money_format'] ?? null),
                'signature' => $signature,
            ])->render();
        }

        return $this->documentHtml($this->document($snapshot, $signature), $draft);
    }

    /**
     * Get the template of the invoice's PDF: v1 for a snapshot of version 1; for a newer one, the template of the
     * generated file, which a render replaces, when it is a newer one still, or else the newest one.
     *
     * @param Invoice $invoice
     *
     * @return string
     */
    public function templateFor(Invoice $invoice): string
    {
        if ((int) data_get($invoice->snapshot, 'schema_version', 1) < 2) {
            return 'v1';
        }

        $file = $invoice->primaryFile;
        $stored = $file?->collection === Invoice::GENERATED_COLLECTION ? data_get($file->metadata, 'template_version') : null;

        return $stored !== 'v1' && array_key_exists((string) $stored, self::TEMPLATES) ? $stored : self::TEMPLATE_VERSION;
    }

    /**
     * Render the PDF and attach it to the invoice as its generated, primary document, named by its contract's file
     * name template; one rendered again, as its stored file is missing, keeps the name it was given.
     *
     * @param Invoice $invoice
     *
     * @return File
     */
    public function attachGenerated(Invoice $invoice): File
    {
        $template = $this->templateFor($invoice);
        $previous = $invoice->primaryFile;
        $name = $previous?->collection === Invoice::GENERATED_COLLECTION ? $previous->name : $this->fileNames->forInvoice($invoice);

        $file = $invoice->attachContents(
            $this->render($invoice, $template),
            $name,
            Invoice::GENERATED_COLLECTION,
            ['template_version' => $template, 'schema_version' => data_get($invoice->snapshot, 'schema_version')],
        );

        $invoice->forceFill(['primary_file_id' => $file->getKey()])->save();

        return $file;
    }

    /**
     * Build what template v3 prints of a snapshot of version 2 or 3.
     *
     * @param array $snapshot
     * @param string|null $signature
     *
     * @return InvoiceDocument
     */
    public function document(array $snapshot, ?string $signature = null): InvoiceDocument
    {
        $locale = $snapshot['locale'] ?? 'en';
        $label = fn (string $key, array $replace = []) => trans("invoice.labels.$key", $replace, $locale);
        // The contract's date format, which the freeze kept; an older snapshot writes the month as a word
        $date = fn (?string $value) => DocumentDate::format($value, $locale, $snapshot['presentation']['date_format'] ?? null);
        $money = MoneyFormatter::of($snapshot['money_format'] ?? null);

        $invoice = $snapshot['invoice'] ?? [];
        $profile = $snapshot['profile'] ?? [];
        $client = $snapshot['client'] ?? [];
        $contract = $snapshot['contract'] ?? null;
        $account = $snapshot['account'] ?? [];
        $totals = $snapshot['totals'] ?? [];
        $presentation = $snapshot['presentation'] ?? [];
        $currency = $invoice['currency'] ?? '';
        $style = $this->style($presentation['style'] ?? null);

        $count = count($snapshot['items'] ?? []);
        $items = array_map(fn (array $item, int $index) => [
            'position' => (string) $item['position'],
            'codeLine' => implode(' · ', array_filter([$item['project_code'] ?? null, $item['charge_type'] ?? null])),
            'description' => (string) $item['description'],
            'qty' => trim($money->amount($item['quantity']) . ' ' . $label('unit.' . $item['unit'])),
            'price' => $money->amount($item['unit_price']),
            'amount' => $money->amount($item['amount']),
            'rowClass' => ($index % 2 === 0 ? 'odd' : 'even') . ($index === $count - 1 ? ' last' : ''),
        ], $snapshot['items'] ?? [], array_keys($snapshot['items'] ?? []));

        $subtotals = ($totals['adjustment_amount'] ?? '0.00') === '0.00' ? [] : [
            ['label' => $label('subtotal'), 'value' => $money->amount($totals['subtotal'] ?? 0)],
            ['label' => ($totals['adjustment_label'] ?? null) ?: $label('adjustment'), 'value' => $money->amount($totals['adjustment_amount'])],
        ];

        $paymentBlocks = $this->paymentBlocks($snapshot, $currency, $label);
        $keys = [...array_column(array_merge(...array_column($paymentBlocks, 'rows')), 'label'), $label('purpose_short')];

        // A schema 2 snapshot has a footer note instead of the notes, which prints as the other note
        $otherNote = array_key_exists('other_note', $presentation) ? $presentation['other_note'] : ($snapshot['footer_note'] ?? null);
        $paymentNote = $presentation['payment_note'] ?? null;

        return new InvoiceDocument(
            style: $style,
            locale: $locale,
            profile: [
                'name' => (string) ($profile['name'] ?? ''),
                'monogram' => $this->monogram((string) ($profile['name'] ?? '')),
                'addressLines' => $this->lines($profile['address'] ?? null),
                'contacts' => array_values(array_filter([
                    filled($profile['tax_id'] ?? null)
                        ? $label(($profile['tax_id_kind'] ?? null) === 'passport' ? 'passport' : 'tax_id') . ': ' . $profile['tax_id']
                        : null,
                    ($profile['email'] ?? null) ?: null,
                    ($profile['phone'] ?? null) ?: null,
                ])),
            ],
            number: (string) ($invoice['number'] ?? ''),
            issuedAt: $date($invoice['issued_at'] ?? null),
            dueAt: empty($invoice['due_at']) ? null : $date($invoice['due_at']),
            periodStart: $date($invoice['period_start'] ?? null),
            periodEnd: $date($invoice['period_end'] ?? null),
            client: [
                'name' => (string) ($client['name'] ?? ''),
                'addressLines' => $this->clientAddress($client),
                'vatNumber' => ($client['vat_number'] ?? null) ?: null,
                'taxId' => ($client['tax_id'] ?? null) ?: null,
            ],
            showContract: ($presentation['show_contract'] ?? true) && $contract !== null,
            contractTitle: $contract === null ? null
                : trim($contract['name'] . (filled($contract['number'] ?? null) ? ' ' . $label('number') . ' ' . $contract['number'] : '')),
            contractDate: $contract === null ? null : $date($contract['started_at'] ?? null),
            currency: $currency,
            items: $items,
            itemsColWidths: $this->itemsColWidths($items, $currency, $label, $style),
            subtotals: $subtotals,
            total: $money->money($totals['total'] ?? 0, $currency),
            paymentBlocks: $paymentBlocks,
            kvKeyWidth: $this->ceil(max(array_map(fn (string $key) => $this->textWidth($key, 'DejaVu Sans', 'normal', 7.5), $keys))),
            paymentPurpose: (string) ($presentation['payment_purpose'] ?? ''),
            actNote: ($presentation['act_note'] ?? null) ?: null,
            paymentNote: filled($paymentNote) ? (string) $paymentNote : null,
            otherNote: filled($otherNote) ? (string) $otherNote : null,
            layout: $this->layout($style),
            signature: $signature,
            // On two lines, unless the contract's snapshot says one; older snapshots printed it on two
            periodWrapped: (bool) ($presentation['period_wrapped'] ?? true),
        );
    }

    /**
     * Get the content widths of the items' columns in pt, which fit their contents: the number column its numbers,
     * and each of quantity, price and amount its longest value or the longest word of its header (a header may wrap),
     * in the style's font of the headers. The cells' padding adds the space before a value; the description takes
     * the rest.
     *
     * @param array<int, array{position: string, qty: string, price: string, amount: string}> $items
     * @param string $currency
     * @param callable(string, array=): string $label
     * @param InvoiceStyle $style
     *
     * @return array{no: float, qty: float, price: float, amount: float}
     */
    public function itemsColWidths(array $items, string $currency, callable $label, InvoiceStyle $style = InvoiceStyle::Outlined): array
    {
        [$family, $weight, $size, $spacing] = $this->headerFont($style);

        $value = fn (string $text) => $this->textWidth($text, 'DejaVu Sans Mono', 'normal', 7.5);
        $header = fn (string $text) => max(array_map(
            fn (string $word) => $this->textWidth(mb_strtoupper($word), $family, $weight, $size, $spacing * $size),
            explode(' ', $text),
        ));
        $column = fn (string $key, string $heading) => $this->ceil(max(
            $header($heading),
            ...array_map(fn (array $item) => $value($item[$key]), $items ?: [[$key => '']]),
        ));

        return [
            'no' => $column('position', $label('col_no')),
            'qty' => $column('qty', $label('col_qty')),
            'price' => $column('price', $label('col_price', ['cur' => $currency])),
            'amount' => $column('amount', $label('col_amount', ['cur' => $currency])),
        ];
    }

    /**
     * Get the monogram of a name: the first letters of its second and first words (`Prykhodko Andrii` → `AP`), or the
     * first two letters of a name of one word, upper-cased.
     *
     * @param string $name
     *
     * @return string
     */
    public function monogram(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = count($words) > 1
            ? mb_substr($words[1], 0, 1) . mb_substr($words[0], 0, 1)
            : mb_substr($words[0] ?? '', 0, 2);

        return mb_strtoupper($letters);
    }

    /**
     * Get the style of a snapshot's presentation: `outlined` when it has none (version 2), or one, which the catalogue
     * no longer has, which is logged.
     *
     * @param string|null $key
     *
     * @return InvoiceStyle
     */
    protected function style(?string $key): InvoiceStyle
    {
        $style = InvoiceStyle::tryFrom((string) $key);

        if ($style === null && $key !== null) {
            Log::warning('An invoice is rendered as outlined, since its style is unknown.', ['style' => $key]);
        }

        return $style ?? InvoiceStyle::Outlined;
    }

    /**
     * Get the structure of the style: whether its head is in a band, its content wrapped over its decoration, which
     * rules it has, whether its strip is boxed, the monogram in its title, the elements of its decoration and the
     * data URI of its SVG layer.
     *
     * @param InvoiceStyle $style
     *
     * @return array{banded: bool, wrapped: bool, ruleUnderHead: bool, ruleHead: bool, ruleDouble: bool, boxed: bool, mark: bool, frame: array<int, string>, layer: string|null}
     */
    protected function layout(InvoiceStyle $style): array
    {
        $plain = [InvoiceStyle::Outlined, InvoiceStyle::Simplified, InvoiceStyle::Colored];
        $layer = resource_path("invoice-decor/{$style->value}.svg");

        return [
            'banded' => in_array($style, [InvoiceStyle::Colored, InvoiceStyle::Andriichello, InvoiceStyle::AndriichelloSchema,
                InvoiceStyle::AndriichelloCarpathians], true),
            'wrapped' => !in_array($style, $plain, true),
            'ruleUnderHead' => !in_array($style, [...$plain, InvoiceStyle::Andriichello], true),
            'ruleHead' => $style === InvoiceStyle::Simplified,
            'ruleDouble' => $style === InvoiceStyle::Outlined,
            'boxed' => $style !== InvoiceStyle::Simplified,
            'mark' => $style === InvoiceStyle::Andriichello,
            'frame' => match ($style) {
                InvoiceStyle::Outlined => ['rule-foot'],
                InvoiceStyle::Colored => ['foot-band'],
                InvoiceStyle::Vivid => ['topbar'],
                InvoiceStyle::Freeform, InvoiceStyle::FreeformMono => ['shape c1', 'shape c2', 'shape c3', 'shape ring', 'shape sq', 'shape dot'],
                default => [],
            },
            'layer' => is_file($layer) ? 'data:image/svg+xml;base64,' . base64_encode((string) file_get_contents($layer)) : null,
        ];
    }

    /**
     * Get the font of the items' headers in the style: its family, weight, size in pt and letter spacing in em.
     *
     * @param InvoiceStyle $style
     *
     * @return array{0: string, 1: string, 2: float, 3: float}
     */
    protected function headerFont(InvoiceStyle $style): array
    {
        return match ($style) {
            InvoiceStyle::Freeform, InvoiceStyle::FreeformMono, InvoiceStyle::FreeformFacets, InvoiceStyle::FreeformBlocks,
            InvoiceStyle::AndriichelloCarpathians => ['Unbounded', '600', 5.6, 0.04],
            InvoiceStyle::Andriichello => ['Plex Mono', 'bold', 6.0, 0.06],
            InvoiceStyle::AndriichelloSchema => ['Plex Mono', 'bold', 6.0, 0.04],
            InvoiceStyle::Monochrome => ['DejaVu Sans', 'bold', 6.0, 0.1],
            default => ['DejaVu Sans', 'bold', 6.0, 0.04],
        };
    }

    /**
     * Get the families, which the style uses beyond DejaVu and the invoice number's own.
     *
     * @param InvoiceStyle $style
     *
     * @return array<int, string>
     */
    protected function families(InvoiceStyle $style): array
    {
        return match ($style) {
            InvoiceStyle::Freeform, InvoiceStyle::FreeformMono, InvoiceStyle::FreeformFacets, InvoiceStyle::FreeformBlocks,
            InvoiceStyle::AndriichelloCarpathians => ['Unbounded'],
            InvoiceStyle::Andriichello, InvoiceStyle::AndriichelloSchema => ['Plex Mono'],
            default => [],
        };
    }

    /**
     * Get the CSS of the style: the shared rules, then its own.
     *
     * @param InvoiceStyle $style
     *
     * @return string
     */
    protected function css(InvoiceStyle $style): string
    {
        return file_get_contents(resource_path('invoice-styles/base.css'))
            . file_get_contents(resource_path("invoice-styles/{$style->value}.css"));
    }

    /**
     * Render the HTML of template v3 for the document, marked as a draft across every page for a draft's preview.
     *
     * @param InvoiceDocument $document
     * @param bool $draft
     *
     * @return string
     */
    protected function documentHtml(InvoiceDocument $document, bool $draft = false): string
    {
        $this->metrics ??= $this->fonts->metrics();

        return view(self::TEMPLATES['v3'], [
            'doc' => $document,
            'css' => $this->css($document->style),
            'draftMark' => $draft ? trans('invoice.labels.draft', [], $document->locale) : null,
        ])->render();
    }

    /**
     * Make a dompdf document of the HTML on A4, embedding only the glyphs in use, rather than whole fonts (megabytes
     * per PDF).
     *
     * @param string $html
     *
     * @return DomPdfWrapper
     */
    protected function pdf(string $html): DomPdfWrapper
    {
        return Pdf::loadHTML($html)->setPaper('a4')->setOption('isFontSubsettingEnabled', true);
    }

    /**
     * Number every page at its bottom right, as the style's `.pager` rules place it: "Page 1 of 2", the label in the
     * pager's font and the numbers in DejaVu Sans Mono, right-aligned 30pt from the page's edge.
     *
     * @param Canvas $canvas
     * @param InvoiceDocument $document
     *
     * @return void
     */
    protected function numberPages(Canvas $canvas, InvoiceDocument $document): void
    {
        $pager = $this->pager($document->style);
        $label = trans('invoice.labels.page_of', [], $document->locale);
        $color = array_map(fn (string $hex) => hexdec($hex) / 255, str_split(ltrim($pager['color'], '#'), 2));

        $canvas->page_script(function (int $page, int $total, Canvas $canvas, FontMetrics $metrics) use ($pager, $label, $color) {
            $text = $metrics->getFont($pager['family']) ?? $metrics->getFont('DejaVu Sans');
            $mono = $metrics->getFont('DejaVu Sans Mono');
            $parts = preg_split('/(:page|:total)/', $label, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $runs = array_map(fn (string $part) => match ($part) {
                ':page' => [(string) $page, $mono],
                ':total' => [(string) $total, $mono],
                default => [$part, $text],
            }, $parts);

            $width = array_sum(array_map(fn (array $run) => $metrics->getTextWidth($run[0], $run[1], 7), $runs));
            $x = $canvas->get_width() - 30 - $width;
            $y = $canvas->get_height() - $pager['bottom'] - 8.5;

            foreach ($runs as [$part, $font]) {
                $canvas->text($x, $y, $part, $font, 7, $color);
                $x += $metrics->getTextWidth($part, $font, 7);
            }
        });
    }

    /**
     * Get where the style's page number goes, and how it looks, from its `.pager` rules: its distance from the
     * page's bottom in pt, its colour and its font.
     *
     * @param InvoiceStyle $style
     *
     * @return array{bottom: float, color: string, family: string}
     */
    protected function pager(InvoiceStyle $style): array
    {
        $pager = ['bottom' => 12.0, 'color' => '#5A5F6B', 'family' => 'DejaVu Sans'];

        preg_match_all('/([^{}]*\.pager)\s*\{([^}]*)}/', $this->css($style), $rules, PREG_SET_ORDER);

        foreach ($rules as [, , $body]) {
            if (preg_match('/bottom:\s*([\d.]+)pt/', $body, $match)) {
                $pager['bottom'] = (float) $match[1];
            }

            if (preg_match('/color:\s*(#[0-9A-Fa-f]{6})/', $body, $match)) {
                $pager['color'] = $match[1];
            }

            if (preg_match("/font-family:\s*'([^']+)'/", $body, $match)) {
                $pager['family'] = $match[1];
            }
        }

        return $pager;
    }

    /**
     * Get the blocks of the payment details (invoice.md §4): one «Payment details (…)» section per set of requisites
     * the invoice prints, then the currency and the purpose. One section (or none) ends with them; of two or more,
     * each is titled with its parentheses and the currency and the purpose follow once, untitled. A snapshot before
     * schema 4 keeps the account's requisites, which print as one section, as frozen.
     *
     * @param array $snapshot
     * @param string $currency
     * @param callable(string, array): string $label
     *
     * @return list<array{label: string|null, rows: list<array{label: string, value: string, mono: bool}>, purpose: bool}>
     */
    protected function paymentBlocks(array $snapshot, string $currency, callable $label): array
    {
        $account = $snapshot['account'] ?? [];
        $schema = (int) ($snapshot['schema_version'] ?? 1);
        $tail = [['label' => $label('currency'), 'value' => (string) (($account['currency'] ?? null) ?: $currency), 'mono' => false]];
        $sections = array_key_exists('payment_sections', $snapshot)
            ? array_map(fn (array $section) => [
                'title' => filled($section['title'] ?? null) ? (string) $section['title'] : null,
                'rows' => $this->requisiteRows($section, $label, $schema),
            ], $snapshot['payment_sections'])
            : [['title' => null, 'rows' => $this->requisiteRows($account, $label, $schema)]];
        $heading = fn (?string $title) => $title === null ? $label('payment_details') : $label('payment_details_titled', ['title' => $title]);

        if (count($sections) <= 1) {
            $section = $sections[0] ?? ['title' => null, 'rows' => []];

            return [['label' => $heading($section['title']), 'rows' => [...$section['rows'], ...$tail], 'purpose' => true]];
        }

        return [
            ...array_map(fn (array $section) => ['label' => $heading($section['title']), 'rows' => $section['rows'], 'purpose' => false], $sections),
            ['label' => null, 'rows' => $tail, 'purpose' => true],
        ];
    }

    /**
     * Get the rows of a set of requisites, which print, in the order its owner put them (without an order: its
     * fields, then its details as they were typed; `InvoiceRequisites`), each field under its owner's label, else the
     * invoice's language's: the code «SWIFT / BIC», but «SWIFT» in a snapshot of schema 4, where a BIC was apart.
     *
     * @param array $requisites
     * @param callable(string, array): string $label
     * @param int $schema The snapshot's schema.
     *
     * @return list<array{label: string, value: string, mono: bool}>
     */
    protected function requisiteRows(array $requisites, callable $label, int $schema): array
    {
        $fields = ['holder_name' => ['beneficiary', false], 'bank_name' => ['bank', false], 'iban' => ['iban', true],
            'account_number' => ['account_number', true], 'swift' => [$schema === 4 ? 'swift_alone' : 'swift', true], 'bic' => ['bic', true]];
        $rows = [];

        foreach (InvoiceRequisites::ordered($requisites) as $requisite) {
            if ($requisite['shown']) {
                [$key, $mono] = $requisite['field'] === null ? [null, true] : $fields[$requisite['field']];
                $rows[] = ['label' => $requisite['label'] ?? $label((string) $key), 'value' => $requisite['value'], 'mono' => $mono];
            }
        }

        return $rows;
    }

    /**
     * Measure the text in the font of dompdf, in pt.
     *
     * @param string $text
     * @param string $family
     * @param string $weight `normal`, `600` or `bold`.
     * @param float $size
     * @param float $letterSpacing
     *
     * @return float
     */
    protected function textWidth(string $text, string $family, string $weight, float $size, float $letterSpacing = 0.0): float
    {
        $this->metrics ??= $this->fonts->metrics();

        return $this->metrics->getTextWidth($text, $this->metrics->getFont($family, $weight), $size, 0.0, $letterSpacing);
    }

    /**
     * Round the width up to a tenth of a pt.
     *
     * @param float $width
     *
     * @return float
     */
    protected function ceil(float $width): float
    {
        return ceil($width * 10) / 10;
    }

    /**
     * Split a text, which may have several lines, into its lines, which aren't blank.
     *
     * @param string|null $text
     *
     * @return array<int, string>
     */
    protected function lines(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $text) ?: []), fn (string $line) => $line !== ''));
    }

    /**
     * Get the lines of the snapshot's client address: its text as typed, line by line, and none without an address,
     * as the country prints only in the text; or, in a snapshot of before 2026-10-30, of its parts as they printed
     * then: the lines, the city with the postal code, and the country.
     *
     * @param array $client
     *
     * @return array<int, string>
     */
    protected function clientAddress(array $client): array
    {
        $address = $client['address'] ?? null;

        if (!is_array($address) || array_key_exists('text', $address)) {
            return $this->lines($address['text'] ?? null);
        }

        return array_values(array_filter([
            ...($address['lines'] ?? []),
            trim(($address['city'] ?? '') . ' ' . ($address['zip'] ?? '')),
            $client['country'] ?? null,
        ], fn (?string $line) => filled($line)));
    }

    /**
     * Get the signature image of the snapshot's profile as a data URI, or null. The snapshot's file is looked up among
     * the signatures of the invoice's own profile only, so an id, which names another profile's file (a snapshot
     * restored from a backup, backups.md §4.2), renders no signature rather than someone else's.
     *
     * @param Invoice $invoice
     * @param array $snapshot
     *
     * @return string|null
     */
    protected function signature(Invoice $invoice, array $snapshot): ?string
    {
        $id = data_get($snapshot, 'profile.signature_file_id');
        $file = $id ? File::query()
            ->where('fileable_type', (new Profile)->getMorphClass())
            ->where('fileable_id', $invoice->profile_id)
            ->inCollection(Profile::SIGNATURE_COLLECTION)
            ->find($id) : null;
        $contents = $file?->contents();

        return $contents === null ? null : 'data:' . $file->mime_type . ';base64,' . base64_encode($contents);
    }
}
