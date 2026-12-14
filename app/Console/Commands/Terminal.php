<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\AppTerminal;
use PryTax\Console\Terminal\InvoicesData;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\PlainOverview;
use PryTax\Console\Terminal\SessionSource;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalFiles;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalText;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;

/**
 * Class Terminal.
 *
 * The terminal's overview of a ФОП's quarters and taxes, read-only: every year from the first with data, each with
 * its quarters, their income, ЄП, ВЗ, ЄСВ and status. On a terminal (stdin and stdout TTYs, interaction allowed) the
 * full-screen app, opened where `--open` says (the overview, a quarter, the invoices in a filter, an invoice);
 * otherwise (piped, `--no-interaction`) the overview printed once as a plain aligned table, or with `--json` the same
 * data (`OverviewData`) as JSON on one line. It reads as `--user` (or the only user), the ФОП of `--profile` (or the
 * only one), in `--locale` (or the user's language), and keeps nothing. `--resume` is the launcher's: after the app
 * handed over to save a PDF (exit code 75, `TerminalFiles`), it starts where the app was (the state it kept, which is
 * then deleted; without one, as usual) and says on the footer what the launcher saved.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:terminal
    {--user= : The e-mail of the user to read as; the only user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--theme=auto : The full-screen app\'s theme: auto, light or dark}
    {--ascii : The full-screen app without box drawing or block glyphs}
    {--open= : Where the full-screen app opens: overview, quarter:2026Q3, invoices, invoices:unpaid, invoices:drafts or invoice:<number or id>}
    {--resume : The launcher\'s: start where the app handed over to save a file, and say what was saved}
    {--json : The overview as JSON, on one line}')]
#[Description('Show a ФОП\'s quarters and taxes: a full-screen overview on a terminal, a table or JSON otherwise')]
class Terminal extends TerminalCommand
{
    /**
     * The themes of the full-screen app.
     *
     * @var list<string>
     */
    public const array THEMES = ['auto', 'light', 'dark'];

    /**
     * The abilities on the models, which the read needs, as the API's endpoints do.
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', TaxPayment::class => 'viewAny', Payment::class => 'viewAny'];

    /**
     * Where the full-screen app opens, as `--open` says.
     *
     * @var array<string, mixed>
     */
    protected array $place = [];

    /**
     * Refuse a theme or a place, which isn't one.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        $theme = (string) $this->option('theme');

        if (!in_array($theme, self::THEMES, true)) {
            throw new TerminalException(trans('terminal.errors.theme', ['theme' => $theme]));
        }

        $this->place = self::placeOf($this->option('open'), CarbonImmutable::now());
    }

    /**
     * Get the place of `--open`, as `TerminalApp::goTo()` takes it: `overview`; `quarter:2026Q3` (the last completed
     * quarter without one); `invoices`, `invoices:all`, `invoices:unpaid`, `invoices:drafts`; `invoice:<number or
     * id>`; nothing for none.
     *
     * @param string|null $open
     * @param CarbonImmutable $today
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public static function placeOf(?string $open, CarbonImmutable $today): array
    {
        $open = trim((string) $open);
        [$name, $value] = array_pad(explode(':', $open, 2), 2, null);
        $value = $value === null ? null : trim($value);
        $refuse = fn () => new TerminalException(trans('terminal.errors.open', ['place' => $open]));

        return match (mb_strtolower(trim($name))) {
            '' => [],
            'overview' => $value === null ? ['screen' => TerminalApp::Overview] : throw $refuse(),
            'quarter' => (function () use ($value, $today, $refuse) {
                try {
                    [$year, $quarter] = Declaration::periodOf($value, $today);
                } catch (TerminalException) {
                    throw $refuse();
                }

                return ['screen' => TerminalApp::Quarter, 'opened' => [[$year, $quarter]], 'quarter' => [$year, $quarter], 'anchor' => null];
            })(),
            'invoices' => match (true) {
                $value === null || $value === '' => ['screen' => TerminalApp::Invoices],
                isset(InvoicesData::FILTERS[mb_strtolower($value)]) => ['screen' => TerminalApp::Invoices, 'filter' => mb_strtolower($value)],
                default => throw $refuse(),
            },
            'invoice' => $value === null || $value === '' ? throw $refuse() : ['screen' => TerminalApp::Invoice, 'seek' => $value],
            default => throw $refuse(),
        };
    }

    /**
     * Show the overview.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function readAs(TerminalSession $session): int
    {
        if ($this->isOnTerminal()) {
            return $this->runFullScreen($session);
        }

        $overview = $this->overviewOf($session, $session->profile($this->option('profile')));

        if ($this->option('json')) {
            $this->printJson($overview);

            return self::SUCCESS;
        }

        $this->printTable($overview);

        return self::SUCCESS;
    }

    /**
     * Run the full-screen app (`TerminalApp`), on the ФОП of `--profile` (strictly), or the only (or only active)
     * one, or else on the ФОП picker; where `--open` says, in `--theme`, with `--ascii`.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function runFullScreen(TerminalSession $session): int
    {
        $files = TerminalFiles::fromEnvironment(getenv());
        [$place, $profile, $notice] = self::resumed($files, (bool) $this->option('resume'), $this->place, $session->profiles()->pluck('id')->all());

        $app = new TerminalApp(
            new SessionSource($session),
            new AppTerminal,
            $this->output->getOutput(),
            $profile ?? $this->profileToOpen($session),
            (string) $this->option('theme'),
            (bool) $this->option('ascii'),
            getenv(),
            $place,
            $files,
        );
        $app->notice = $notice;

        return $app->run();
    }

    /**
     * Get where the app starts: with `--resume`, the place the app kept when it handed over (taken, so deleted), on its
     * ФОП when that can still be seen; else `--open`'s place, on the ФОП `--profile` names; and the footer's notice of
     * what the launcher saved meanwhile, or null.
     *
     * @param TerminalFiles $files
     * @param bool $resume
     * @param array<string, mixed> $place `--open`'s place.
     * @param list<int> $profiles The ids of the ФОП the session sees.
     *
     * @return array{0: array<string, mixed>, 1: int|null, 2: string|null}
     */
    public static function resumed(TerminalFiles $files, bool $resume, array $place, array $profiles): array
    {
        $state = $resume ? $files->takeResume() : null;
        $notice = self::savedNotice($files->saved());

        if ($state === null) {
            return [$place, null, $notice];
        }

        $profile = is_int($state['profile'] ?? null) && in_array($state['profile'], $profiles, true) ? $state['profile'] : null;

        return [$profile === null ? $place : $state, $profile, $notice];
    }

    /**
     * Get the footer's notice of the files the launcher saved, as it handed them back: those in the folder `./start`
     * was run from (`./name.pdf`) said as saved; any other (a temporary folder, where that folder couldn't be written)
     * said with why it is there; or null for none.
     *
     * @param list<string> $saved
     *
     * @return string|null
     */
    public static function savedNotice(array $saved): ?string
    {
        $here = array_values(array_filter($saved, fn (string $path) => str_starts_with($path, './')));
        $elsewhere = array_values(array_diff($saved, $here));
        $notices = array_filter([
            $here === [] ? null : trans('terminal.pdf.saved', ['path' => implode(', ', $here)]),
            $elsewhere === [] ? null : trans('terminal.pdf.saved_elsewhere', ['path' => implode(', ', $elsewhere)]),
        ]);

        return $notices === [] ? null : implode(' ', $notices);
    }

    /**
     * Get the id of the ФОП the app opens on: the one `--profile` names, or the only (or only active) one; or null,
     * for the picker, when there are several.
     *
     * @param TerminalSession $session
     *
     * @return int|null
     * @throws TerminalException
     */
    protected function profileToOpen(TerminalSession $session): ?int
    {
        $name = trim((string) $this->option('profile'));

        if ($name !== '') {
            return $session->profile($name)->id;
        }

        $profiles = $session->profiles();
        $active = $profiles->where('is_active', true);

        return match (true) {
            $profiles->isEmpty() => throw new TerminalException(trans('terminal.errors.no_profiles')),
            $profiles->count() === 1 => $profiles->first()->id,
            $active->count() === 1 => $active->first()->id,
            default => null,
        };
    }

    /**
     * Read the ФОП's overview.
     *
     * @param TerminalSession $session
     * @param Profile $profile
     *
     * @return array<string, mixed>
     */
    protected function overviewOf(TerminalSession $session, Profile $profile): array
    {
        return $session->read($profile, fn (Profile $profile) => app(OverviewData::class)->make($profile));
    }

    /**
     * Print the overview as a plain aligned table under its header.
     *
     * @param array<string, mixed> $overview
     *
     * @return void
     */
    protected function printTable(array $overview): void
    {
        $text = TerminalText::of($overview['profile']);

        $this->printLines([
            $this->headerOf($overview['profile'], trans('terminal.loaded_at', ['time' => $text->moment($overview['loaded_at'])])),
            '',
            ...PlainOverview::lines($overview),
        ]);
    }
}
