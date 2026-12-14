<?php

namespace PryTax\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\InvoicesData;
use PryTax\Console\Terminal\PlainInvoices;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalText;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;

/**
 * Class Invoices.
 *
 * A ФОП's invoices, read-only, newest first by year, as a plain aligned table (number, client, period, date, total,
 * currency, status, due date, received, left to pay), or with `--json` the same data (`InvoicesData`) on one line:
 * of the statuses `--status` names (`draft`, `ready`, `sent`, `paid`, `cancelled`, or `unpaid` for ready and sent;
 * all by default) issued in `--year` (any by default). The full-screen list is `prytax:terminal --open=invoices`.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:invoices
    {--status= : Only these statuses, comma separated: draft, ready, sent, paid, cancelled, or unpaid (ready and sent)}
    {--year= : Only the invoices issued in this year, such as 2026}
    {--user= : The e-mail of the user to read as; the only user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--json : The invoices as JSON, on one line}')]
#[Description('List a ФОП\'s invoices: number, client, period, total, status, due date, received and left to pay')]
class Invoices extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do.
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', Invoice::class => 'viewAny'];

    /**
     * The statuses asked for, or null for all.
     *
     * @var list<string>|null
     */
    protected ?array $statuses = null;

    /**
     * The year asked for, or null for any.
     *
     * @var int|null
     */
    protected ?int $year = null;

    /**
     * Refuse a status or a year, which isn't one.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        $this->statuses = self::statusesOf($this->option('status'));
        $year = trim((string) $this->option('year'));

        if ($year !== '') {
            // Any year (one without invoices lists none); only what isn't a year is refused
            if (!preg_match('/^\d{4}$/', $year) || (int) $year < 1) {
                throw new TerminalException(trans('terminal.errors.year', ['year' => $year]));
            }

            $this->year = (int) $year;
        }
    }

    /**
     * Get the statuses of `--status`: each of the invoices' statuses named, `unpaid` for ready and sent; null for none.
     *
     * @param string|null $option
     *
     * @return list<string>|null
     * @throws TerminalException
     */
    public static function statusesOf(?string $option): ?array
    {
        $names = array_values(array_filter(array_map(fn (string $name) => mb_strtolower(trim($name)), explode(',', (string) $option))));

        if ($names === []) {
            return null;
        }

        $statuses = [];

        foreach ($names as $name) {
            $named = match (true) {
                $name === 'unpaid' => InvoicesData::FILTERS['unpaid'],
                in_array($name, InvoicesData::FILTERS['all'], true) => [$name],
                default => throw new TerminalException(trans('terminal.errors.invoice_status', ['status' => $name])),
            };

            array_push($statuses, ...$named);
        }

        return array_values(array_intersect(InvoicesData::FILTERS['all'], $statuses));
    }

    /**
     * Show the invoices.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function readAs(TerminalSession $session): int
    {
        $data = $session->read($session->profile($this->option('profile')), fn (Profile $profile) => app(InvoicesData::class)->make($profile, $this->statuses, $this->year));

        if ($this->option('json')) {
            $this->printJson($data);

            return self::SUCCESS;
        }

        $text = TerminalText::of($data['profile']);

        $this->printLines([
            $this->headerOf($data['profile'], trans('terminal.loaded_at', ['time' => $text->moment($data['loaded_at'])])),
            '',
            ...PlainInvoices::lines($data),
        ]);

        return self::SUCCESS;
    }
}
