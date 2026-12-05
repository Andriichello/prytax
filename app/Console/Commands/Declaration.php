<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\PlainDeclaration;
use PryTax\Console\Terminal\QuarterData;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;

/**
 * Class Declaration.
 *
 * One quarter's declaration of a ФОП, read-only, as plain text: the three readings of income, ЄП and ВЗ (since
 * 1 January, previously declared, this quarter), ЄСВ, the income cap, what is left to pay, the deadlines and the
 * status; or with `--json` the quarter's data (`QuarterData`, with its receipts) on one line. The period is `2026Q3`;
 * by default the last completed quarter, the one normally declared.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:declaration
    {period? : The quarter, such as 2026Q3; the last completed one by default}
    {--user= : The e-mail of the user to read as; the only user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--json : The quarter as JSON, on one line}')]
#[Description('Show a ФОП\'s declaration of a quarter: income, ЄП, ВЗ, ЄСВ, what is left to pay and the deadlines')]
class Declaration extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do.
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', TaxPayment::class => 'viewAny', Payment::class => 'viewAny'];

    /**
     * The year and the quarter asked for.
     *
     * @var array{0: int, 1: int}
     */
    protected array $period;

    /**
     * Refuse a period, which isn't a quarter.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        $this->period = self::periodOf($this->argument('period'), CarbonImmutable::now());
    }

    /**
     * Show the declaration.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function readAs(TerminalSession $session): int
    {
        [$year, $quarter] = $this->period;
        $data = $session->read($session->profile($this->option('profile')), fn (Profile $profile) => app(QuarterData::class)->make($profile, $year, $quarter));

        if ($this->option('json')) {
            $this->printJson($data);

            return self::SUCCESS;
        }

        $this->printLines([$this->headerOf($data['profile']), '', ...PlainDeclaration::lines($data)]);

        return self::SUCCESS;
    }

    /**
     * Get the year and the quarter of a period such as `2026Q3` (or `2026-q3`), or the last completed quarter before
     * today's when none is given.
     *
     * @param string|null $period
     * @param CarbonImmutable $today
     *
     * @return array{0: int, 1: int}
     * @throws TerminalException
     */
    public static function periodOf(?string $period, CarbonImmutable $today): array
    {
        $period = trim((string) $period);

        if ($period === '') {
            $previous = $today->startOfQuarter()->subDay();

            return [$previous->year, $previous->quarter];
        }

        if (!preg_match('/^(\d{4})\s*-?\s*[Qq]([1-4])$/', $period, $matches) || (int) $matches[1] < 2000 || (int) $matches[1] > 2100) {
            throw new TerminalException(trans('terminal.errors.period', ['period' => $period]));
        }

        return [(int) $matches[1], (int) $matches[2]];
    }
}
