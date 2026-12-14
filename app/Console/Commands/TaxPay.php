<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Laravel\Prompts\ConfirmPrompt;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\FormSelect;
use PryTax\Console\Terminal\NewReceipt;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\QuarterTaxes;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalText;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class TaxPay.
 *
 * A quarter's taxes paid in one command (R4, design §4 "Taxes on the quarter screen", `P`): every unpaid line of the
 * quarter (the tax ledger's obligations: a receipt's ЄП and ВЗ, ЄСВ's months), or of the taxes `--tax` names, recorded
 * paid on `--date` (today by default) from `--account` (the primary account taxes are paid from, or the only one, by
 * default), each as the web app's form records it (`QuarterTaxes`: `POST tax-payments`). Sent and failed payments are
 * left as they are: the sent ones, which aren't confirmed yet, are said (how many, their sums per tax, that each is
 * confirmed with `p` on its line); a failed one's obligation is an unpaid line again. The period is `2026Q3`, as
 * `prytax:declaration` reads it (the last completed quarter by default). A role that may not record tax payments is
 * refused before anything is read, and a date after today is refused. It prints the lines, the sums per tax, the
 * account, the date and what it leaves out first; on a terminal it asks before writing (and chooses the account where
 * several are listed and none is primary), `--yes` doesn't; without one (piped, `--no-interaction`, `--json`) it
 * writes nothing without `--yes`. The lines are recorded one by one and the first refusal stops it: it exits 1 saying
 * how many were recorded and which line was refused, with the API's message. After it, it says what is still to pay
 * for the quarter, as its declaration says. `--json` prints one object on one line: the payments recorded (each the
 * API's data), what was left out (`left_out.sent`: how many, the sums per tax), what is still to pay (`to_pay`: the
 * total and each tax's, read again after the write) and the refusal (`refused`: the line and the message, or null). A
 * quarter without unpaid lines writes nothing and succeeds.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:tax:pay
    {period? : The quarter, such as 2026Q3; the last completed one by default}
    {--tax= : Only these taxes, comma-separated: single_tax (ЄП), military_levy (ВЗ), social_contribution (ЄСВ); all by default}
    {--date= : The day they were paid, such as 2026-12-05; today by default}
    {--account= : The account they were paid from: its id or part of its name; the primary (or only) one taxes are paid from by default}
    {--yes : Write without asking; needed without a terminal}
    {--user= : The e-mail of the user to act as; the terminal\'s acting user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--json : The payments recorded (the API\'s data) as JSON, on one line}')]
#[Description('Record every unpaid tax line of a quarter (ЄП, ВЗ, ЄСВ) as paid, as the web app records each')]
class TaxPay extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do (the write is the API's to allow).
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', TaxPayment::class => 'viewAny', Payment::class => 'viewAny'];

    /**
     * What the options give, once checked: the year and quarter, the taxes, the date.
     *
     * @var array{period?: array{0: int, 1: int}, taxes?: list<string>, date?: string}
     */
    protected array $checked = [];

    /**
     * The names a tax may be given by, lower case.
     *
     * @var array<string, string>
     */
    public const array TAX_NAMES = [
        'single_tax' => 'single_tax', 'єп' => 'single_tax', 'ep' => 'single_tax',
        'military_levy' => 'military_levy', 'вз' => 'military_levy', 'vz' => 'military_levy',
        'social_contribution' => 'social_contribution', 'єсв' => 'social_contribution', 'esv' => 'social_contribution',
    ];

    /**
     * Refuse a period, which isn't a quarter, a tax, which isn't one, and a date, which isn't one or is after today.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        $this->checked = ['period' => Declaration::periodOf($this->argument('period'), CarbonImmutable::now())];
        $date = trim((string) $this->option('date'));
        $taxes = trim((string) $this->option('tax'));

        if ($date !== '') {
            $this->checked['date'] = NewReceipt::dateOf($date) ?? throw new TerminalException(trans('terminal.errors.date', ['date' => $date, 'format' => trans('terminal.date_hint')]));
            NewReceipt::assertNotFuture($this->checked['date'], $date);
        }

        if ($taxes !== '') {
            $this->checked['taxes'] = array_values(array_unique(array_map(
                fn (string $tax) => self::TAX_NAMES[mb_strtolower(trim($tax))] ?? throw new TerminalException(trans('terminal.errors.tax', ['tax' => trim($tax)])),
                array_filter(explode(',', $taxes), fn (string $tax) => trim($tax) !== ''),
            )));
        }
    }

    /**
     * Record the quarter's unpaid lines paid.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function readAs(TerminalSession $session): int
    {
        if (!$session->allowsWrites()) {
            throw new TerminalException(trans('terminal.errors.read_only'));
        }

        $session->mayWrite('create', TaxPayment::class, 'tax_pay');
        [$year, $number] = $this->checked['period'];
        $taxes = new QuarterTaxes($session, $session->profile($this->option('profile')));
        $text = $taxes->text();
        $quarter = $taxes->quarter($year, $number);
        $lines = QuarterTaxes::unpaid($quarter, $this->checked['taxes'] ?? []);
        $leftOut = QuarterTaxes::leftOut($quarter, $this->checked['taxes'] ?? []);

        if ($lines === []) {
            if ($this->option('json')) {
                $this->printJson($this->jsonOf([], $leftOut, $quarter, null));
            } else {
                $this->printLines(array_values(array_filter([
                    trans('terminal.taxes.nothing_unpaid', ['quarter' => $text->quarter($number, $year)]),
                    QuarterTaxes::leftOutText($leftOut, $text, true),
                    QuarterTaxes::stillToPay($quarter, $text),
                ])));
            }

            return self::SUCCESS;
        }

        $account = $this->accountOf($taxes);
        $date = $this->checked['date'] ?? CarbonImmutable::today()->toDateString();

        if (!$this->option('json')) {
            $this->printSummary($taxes, $quarter, $lines, $account, $date);

            if ($leftOut !== []) {
                $this->printLines(['  ' . QuarterTaxes::leftOutText($leftOut, $text, true), '']);
            }
        }

        if (!$this->option('yes')) {
            if (!$this->isOnTerminal()) {
                throw new TerminalException(trans('terminal.errors.needs_yes'));
            }

            try {
                $yes = FormPrompts::run(function () {
                    $prompt = new ConfirmPrompt(trans('terminal.taxes.confirm'), true, trans('terminal.taxes.record'), trans('terminal.new_invoice.back'));
                    $prompt->cancelMessage = trans('terminal.form.cancelled');

                    return (bool) $prompt->prompt();
                });
            } catch (FormCancelled) {
                $yes = false;
            }

            if (!$yes) {
                $this->output->getErrorStyle()->writeln(trans('terminal.form.not_written'), OutputInterface::OUTPUT_RAW);

                return self::FAILURE;
            }
        }

        $done = $taxes->payAll($lines, $date, $account);
        // What is still to pay, read again after the write
        $after = $taxes->quarter($year, $number);

        if ($this->option('json')) {
            $this->printJson($this->jsonOf($done['recorded'], $leftOut, $after, $done['refused']));
        }

        if ($done['refused'] !== null) {
            throw new TerminalException(trans('terminal.taxes.paid_some', [
                'done' => count($done['recorded']),
                'count' => count($lines),
                'line' => str_replace("\u{00A0}", ' ', QuarterTaxes::describe($done['refused']['line'], $text)),
                'message' => $done['refused']['message'],
            ]) . ' ' . QuarterTaxes::stillToPay($after, $text));
        }

        if (!$this->option('json')) {
            $this->printLines([
                trans('terminal.taxes.paid_all', ['count' => count($lines), 'totals' => QuarterTaxes::totals($lines, $text), 'date' => $text->date($date)]),
                QuarterTaxes::stillToPay($after, $text),
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * Get the JSON of a run: the payments recorded, what was left out, what is still to pay, the refusal.
     *
     * @param list<array<string, mixed>> $recorded Each the API's data.
     * @param list<array<string, mixed>> $leftOut As `QuarterTaxes::leftOut()` gives them.
     * @param array<string, mixed> $quarter The quarter, read after the write.
     * @param array{line: array<string, mixed>, message: string}|null $refused
     *
     * @return array{recorded: list<array<string, mixed>>, left_out: array<string, mixed>, to_pay: array{total: string, taxes: array<string, string>}, refused: array<string, mixed>|null}
     */
    protected function jsonOf(array $recorded, array $leftOut, array $quarter, ?array $refused): array
    {
        return [
            'recorded' => $recorded,
            'left_out' => QuarterTaxes::leftOutData($leftOut),
            'to_pay' => QuarterTaxes::toPay($quarter),
            'refused' => $refused,
        ];
    }

    /**
     * Get the account the taxes are paid from: the one `--account` names, else the primary one, else the only one,
     * else none; where several are listed and none is primary, the one chosen on a terminal (else refused, naming them).
     *
     * @param QuarterTaxes $taxes
     *
     * @return array{id: int, name: string, currency: string, primary: bool}|null
     * @throws TerminalException
     */
    protected function accountOf(QuarterTaxes $taxes): ?array
    {
        $named = trim((string) $this->option('account'));
        $accounts = $taxes->accounts();

        if ($named !== '' || !QuarterTaxes::choosesAccount($accounts) || !$this->isOnTerminal()) {
            return $taxes->account($named, $accounts);
        }

        $options = [];

        foreach ($accounts as $account) {
            $options[$account['id']] = "{$account['name']} · {$account['currency']}";
        }

        try {
            $chosen = FormPrompts::run(fn () => (new FormSelect(trans('terminal.taxes.choose_account'), $options))->prompt());
        } catch (FormCancelled) {
            throw new TerminalException(trans('terminal.form.not_written'));
        }

        return $taxes->account((string) $chosen, $accounts);
    }

    /**
     * Print what will be recorded under the ФОП's header: each line (tax, what for, amount, deadline), the sums per
     * tax and how many lines, the account and the date.
     *
     * @param QuarterTaxes $taxes
     * @param array<string, mixed> $quarter
     * @param list<array<string, mixed>> $lines
     * @param array{name: string, currency: string}|null $account
     * @param string $date
     *
     * @return void
     */
    protected function printSummary(QuarterTaxes $taxes, array $quarter, array $lines, ?array $account, string $date): void
    {
        $text = $taxes->text();
        $rows = array_map(fn (array $line) => self::lineCells($line, $text), $lines);
        $widths = [];

        foreach ($rows as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index] ?? 0, Cells::width($cell));
            }
        }

        $label = fn (string $key) => trans("terminal.taxes.summary.$key");
        $labels = [$label('total'), $label('account'), $label('date')];
        $labelWidth = max(array_map(Cells::width(...), $labels));

        $this->printLines([
            $this->headerOf(OverviewData::profileOf($taxes->profile), trans('terminal.taxes.heading') . ' · ' . $text->quarter((int) $quarter['quarter'], (int) $quarter['year'])),
            '',
            ...array_map(fn (array $row) => rtrim('  ' . Cells::pad($row[0], $widths[0]) . '  ' . Cells::pad($row[1], $widths[1]) . '  ' . Cells::pad($row[2], $widths[2], true) . '  ' . $row[3]), $rows),
            '',
            '  ' . Cells::pad($labels[0], $labelWidth) . '  ' . QuarterTaxes::totals($lines, $text) . ' · ' . trans('terminal.taxes.summary.lines') . ': ' . count($lines),
            '  ' . Cells::pad($labels[1], $labelWidth) . '  ' . ($account === null ? $label('no_account') : "{$account['name']} · {$account['currency']}"),
            '  ' . Cells::pad($labels[2], $labelWidth) . '  ' . $text->date($date),
            '',
        ]);
    }

    /**
     * Get a line's cells for the summary: the tax, what it is for, the amount, the deadline.
     *
     * @param array<string, mixed> $line
     * @param TerminalText $text
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    protected static function lineCells(array $line, TerminalText $text): array
    {
        [$for, $name] = QuarterTaxes::forOf($line, $text);

        return [
            QuarterTaxes::taxName($line['tax_type']),
            $name === null ? $for : "$for $name",
            $text->money((string) $line['amount']),
            trans('terminal.taxes.due', ['date' => $text->date((string) $line['due_at'])]),
        ];
    }
}
