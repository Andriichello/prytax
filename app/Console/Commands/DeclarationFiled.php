<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Laravel\Prompts\ConfirmPrompt;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\NewReceipt;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\QuarterTaxes;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Profile;
use PryTax\Models\TaxPeriod;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class DeclarationFiled.
 *
 * A quarter's declaration marked submitted in one command (R4, design §4, `D`): the tax period's status `submitted`
 * on `--date` (today by default), through the app's own API (`QuarterTaxes::file`, `PATCH tax-periods/{id}`), which
 * locks the quarter: a receipt in it or in an earlier quarter of its year then needs a correction note (in the web
 * app), as the summary says. `--clear` takes a «filled in» mark back to none; a submitted or accepted declaration
 * can't be taken back (the API changes it only to accepted or rejected), which is refused saying so, as is a quarter
 * not over yet. The period is `2026Q3`, as `prytax:declaration` reads it (the last completed quarter by default). A
 * role that may not change the declaration is refused before anything is read, and a date after today is refused. It
 * prints what changes first (that the mark can't be taken back); on a terminal it asks, with «no» as the default for
 * the submission (`--yes` doesn't ask); without one it writes nothing without `--yes`. A refusal exits 1 with the
 * API's message on stderr.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:declaration:filed
    {period? : The quarter, such as 2026Q3; the last completed one by default}
    {--date= : The day it was submitted, such as 2026-12-05; today by default}
    {--clear : Clear a «filled in» mark instead (a submitted declaration can\'t be taken back)}
    {--yes : Write without asking; needed without a terminal}
    {--user= : The e-mail of the user to act as; the terminal\'s acting user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}')]
#[Description('Mark a quarter\'s declaration as submitted, which locks the quarter')]
class DeclarationFiled extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do (the write is the API's to allow).
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', TaxPeriod::class => 'viewAny'];

    /**
     * What the options give, once checked: the year and quarter, the date.
     *
     * @var array{period?: array{0: int, 1: int}, date?: string}
     */
    protected array $checked = [];

    /**
     * Refuse a period, which isn't a quarter, and a date, which isn't one or is after today.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        $this->checked = ['period' => Declaration::periodOf($this->argument('period'), CarbonImmutable::now())];
        $date = trim((string) $this->option('date'));

        if ($date !== '') {
            $this->checked['date'] = NewReceipt::dateOf($date) ?? throw new TerminalException(trans('terminal.errors.date', ['date' => $date, 'format' => trans('terminal.date_hint')]));
            NewReceipt::assertNotFuture($this->checked['date'], $date);
        }
    }

    /**
     * Mark the declaration submitted, or clear its «filled in» mark.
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

        $session->mayWrite('update', new TaxPeriod, 'declaration');
        [$year, $number] = $this->checked['period'];
        $taxes = new QuarterTaxes($session, $session->profile($this->option('profile')));
        $text = $taxes->text();
        $quarter = $taxes->quarter($year, $number);
        $name = $text->quarter($number, $year);
        $status = (string) $quarter['declaration']['status'];
        $date = $this->checked['date'] ?? CarbonImmutable::today()->toDateString();

        if ($this->option('clear')) {
            if ($status === 'none') {
                $this->printLines([trans('terminal.taxes.nothing_to_clear', ['quarter' => $name])]);

                return self::SUCCESS;
            }

            if ($status !== 'filled') {
                throw new TerminalException(trans('terminal.taxes.cant_clear', ['quarter' => $name, 'status' => trans("terminal.declaration.status.$status")]));
            }

            $summary = trans('terminal.taxes.clear_summary', ['quarter' => $name]);
        } else {
            $why = QuarterTaxes::whyNotFileable($quarter, $text);

            if ($why !== null) {
                throw new TerminalException($why);
            }

            $summary = trans('terminal.taxes.file_summary', ['quarter' => $name, 'status' => trans("terminal.declaration.status.$status"), 'date' => $text->date($date)]);
        }

        $this->printLines([$this->headerOf(OverviewData::profileOf($taxes->profile), trans('terminal.taxes.filed_heading') . ' · ' . $name), '', '  ' . $summary, '']);

        if (!$this->option('yes') && !$this->confirmed()) {
            return self::FAILURE;
        }

        $answer = $this->option('clear') ? $taxes->clear($quarter) : $taxes->file($quarter, $date);

        if (!$answer->ok()) {
            throw new TerminalException(NewInvoice::refusalOf($answer));
        }

        $this->printLines([$this->option('clear')
            ? trans('terminal.taxes.cleared', ['quarter' => $name])
            : trans('terminal.taxes.filed', ['quarter' => $name, 'date' => $text->date($date)])]);

        return self::SUCCESS;
    }

    /**
     * Get the question asked on a terminal before the write: with «no» as the default for the submission, which can't be
     * taken back; «yes» for clearing a «filled in» mark.
     *
     * @param bool $clear
     *
     * @return ConfirmPrompt
     */
    public static function confirmPrompt(bool $clear): ConfirmPrompt
    {
        $prompt = new ConfirmPrompt(trans($clear ? 'terminal.taxes.confirm_clear' : 'terminal.taxes.confirm_file'), $clear, trans('terminal.taxes.mark'), trans('terminal.new_invoice.back'));
        $prompt->cancelMessage = trans('terminal.form.cancelled');

        return $prompt;
    }

    /**
     * Ask on a terminal whether to write; without one, refuse (`--yes` is needed). A no, or the question left, says
     * nothing was written.
     *
     * @return bool
     * @throws TerminalException
     */
    protected function confirmed(): bool
    {
        if (!$this->isOnTerminal()) {
            throw new TerminalException(trans('terminal.errors.needs_yes'));
        }

        try {
            $yes = FormPrompts::run(fn () => (bool) self::confirmPrompt((bool) $this->option('clear'))->prompt());
        } catch (FormCancelled) {
            $yes = false;
        }

        if (!$yes) {
            $this->output->getErrorStyle()->writeln(trans('terminal.form.not_written'), OutputInterface::OUTPUT_RAW);
        }

        return $yes;
    }
}
