<?php

namespace PryTax\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\PlainOverview;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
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
 * full-screen app; otherwise (piped, `--no-interaction`) the overview printed once as a plain aligned table, or with
 * `--json` the same data (`OverviewData`) as JSON on one line. It reads as `--user` (or the only user), the ФОП of
 * `--profile` (or the only one), in `--locale` (or the user's language), and keeps nothing.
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
     * Refuse a theme, which isn't one.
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
     * Run the full-screen app (`--theme`, `--ascii`). For now it prints the table, as off a terminal; the app (with
     * its ФОП picker, when `--profile` names none of several) replaces this.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function runFullScreen(TerminalSession $session): int
    {
        $this->printTable($this->overviewOf($session, $session->profile($this->option('profile'))));

        return self::SUCCESS;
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
