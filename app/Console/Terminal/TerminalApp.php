<?php

namespace PryTax\Console\Terminal;

use Closure;
use Laravel\Prompts\Key;
use Laravel\Prompts\Terminal;
use PryTax\Helpers\Decimal;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class TerminalApp.
 *
 * The full-screen app of `prytax:terminal`: its state (the tab, the screen, the ФОП, the cursor and range, the chart,
 * the invoices' filter and selection, the scrolls), its keys, and its loop over the terminal's keys. Two tabs, `1`
 * the overview (with a quarter's screen under it) and `2` the invoices (with an invoice's screen under it), each
 * remembering its screen; where the app is can be written down (`place()`) and restored (`goTo()`), which `--open`
 * and a restart on the same place use. It runs on the alternate screen with the cursor hidden and the line wrap off,
 * draws whole frames (`Frame`, exactly the terminal's rows) from the home position with each line cleared to its end,
 * re-measures and redraws on a resize (on `SIGWINCH` with `pcntl`, else on every key and idle moment), loads the
 * overview at start, each quarter when it is opened, the invoices when their tab is first shown and an invoice when
 * it is opened (keeping what was loaded until `r`) with a «loading» line meanwhile, and **always restores the
 * terminal** (the cursor, the screen, the line wrap, the tty's mode) on quit, Ctrl+C, an exception, `SIGTERM`,
 * `SIGHUP` and `SIGINT`.
 *
 * It writes through its source, where that is a `TerminalWriter` and the integration allows changes (R4): an
 * invoice's status keys (`z` freeze, `Z` unfreeze, `s` sent, `x` cancel, Backspace/Delete a draft, only those its
 * status allows) ask one question on the footer (`FooterQuestion`: yes or no, or a date), and `n` on the list asks a
 * new invoice's form with Laravel Prompts on the normal screen (`inForm()`: the full screen left and taken back, the
 * tty's mode, the cursor and the size as they were, the Ctrl+C key and Esc cancelling the form only while a SIGINT
 * signal ends the app as SIGTERM does, the form drawn in the app's colours and glyphs, the terminal's liveness not
 * watched meanwhile). `p` on an invoice with something left to pay asks a receipt's form of it, and `+` on the
 * overview, a quarter or the list one without an invoice (`NewReceiptForm`: the API's preview, the NBU rate, the UAH
 * amount, ЄП and ВЗ, before the question), after which everything is read again (the overview, the quarters, the list,
 * the invoice) and an invoice the receipt pays is marked paid. A write's refusal is one line on the footer; after a
 * write the list and the invoice are read again. Without changes allowed the write keys are left out of the footer,
 * and pressing one says where an owner allows them; a key the status allows but the role doesn't says so, naming the
 * role. While the window is too small to draw, only quitting does anything.
 *
 * A quarter's tax lines (the tax ledger's) have a cursor of their own, moved by Tab and Shift+Tab (the arrows still
 * scroll the receipts, or the whole body where it scrolls as one, as before): `p` marks the cursor's line paid (an
 * unpaid one, or a sent payment; a date, today filled in, and the account taxes are paid from, chosen on a form only
 * where several are listed and none is primary), `u` undoes its payment (asked), `P` marks every unpaid line of the
 * quarter paid after a summary (how many, the sums per tax, the sent payments it leaves out), stopping at the first
 * refusal, then says what is still to pay, and `D` marks the declaration submitted (a date; the question says the
 * quarter then locks and the mark can't be taken back, and only `y` does it); `P` and `D` on one quarter only, a range
 * says to open one. Each shows only where it can work (the line, the role's abilities, the quarter's status); after
 * each everything is read again (`QuarterTaxes`).
 *
 * `d` on a frozen invoice saves its PDF (R5), read through the source (`TerminalFileSource`), with or without changes
 * allowed, under the invoice's own file name (`TerminalFiles`): run by the launcher, into the run's outbox, and the app
 * **hands over**: it keeps where it is (`place()`) beside the outbox and ends with exit code 75, restoring the terminal
 * as a quit does, so that the launcher moves the file into the folder it was started from and starts the app again
 * with `--resume`, which comes back to the same place and says what was saved on the footer; run any other way, into
 * the folder it runs in (or `storage/app/terminal/saved/`, saying the folder can't be written), said with its full
 * path on the footer, broken at its `/`, never cut. A draft has no PDF:
 * `d` says to freeze it first.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class TerminalApp
{
    /**
     * The screens.
     *
     * @var string
     */
    public const string Picker = 'picker';

    /**
     * @var string
     */
    public const string Overview = 'overview';

    /**
     * @var string
     */
    public const string Quarter = 'quarter';

    /**
     * @var string
     */
    public const string Help = 'help';

    /**
     * @var string
     */
    public const string Invoices = 'invoices';

    /**
     * @var string
     */
    public const string Invoice = 'invoice';

    /**
     * The tabs, each with its first screen, in the order of their keys (`1`, `2`).
     *
     * @var array<string, string>
     */
    public const array TABS = ['overview' => self::Overview, 'invoices' => self::Invoices];

    /**
     * The tab shown (the one under the help and the picker too).
     *
     * @var string
     */
    public string $tab = 'overview';

    /**
     * The screen each tab shows, as it was left.
     *
     * @var array<string, string>
     */
    public array $tabScreens = self::TABS;

    /**
     * The screen shown.
     *
     * @var string
     */
    public string $screen = self::Overview;

    /**
     * The screen under the help.
     *
     * @var string
     */
    public string $under = self::Overview;

    /**
     * The ФОП, which can be shown.
     *
     * @var list<array{id: int, full_name: string, short_name: string, is_active: bool}>
     */
    public array $profiles = [];

    /**
     * The picker's cursor.
     *
     * @var int
     */
    public int $pick = 0;

    /**
     * The ФОП shown, or null before one is chosen.
     *
     * @var int|null
     */
    public ?int $profile;

    /**
     * The ФОП's overview, once loaded.
     *
     * @var array<string, mixed>|null
     */
    public ?array $overview = null;

    /**
     * The quarters loaded, by `year-quarter`.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $quarters = [];

    /**
     * The cursor's quarter: its index in `OverviewScreen::quarters()`, newest first.
     *
     * @var int
     */
    public int $cursor = 0;

    /**
     * The other end of a range, or null.
     *
     * @var int|null
     */
    public ?int $anchor = null;

    /**
     * The panel's chart: `quarters` or `years`.
     *
     * @var string
     */
    public string $chart = 'quarters';

    /**
     * The quarters opened, oldest first, as pairs of a year and a quarter.
     *
     * @var list<array{0: int, 1: int}>
     */
    public array $opened = [];

    /**
     * The first table row shown on the overview.
     *
     * @var int
     */
    public int $offset = 0;

    /**
     * The first receipt's line shown on a quarter.
     *
     * @var int
     */
    public int $scroll = 0;

    /**
     * The tax line the quarter's cursor is on: its index in `QuarterScreen::taxLinesOf()`.
     *
     * @var int
     */
    public int $taxLine = 0;

    /**
     * The first row of the quarter's tax lines' window.
     *
     * @var int
     */
    public int $taxOffset = 0;

    /**
     * Whether the tax lines' cursor moved since the quarter was drawn, so the body is scrolled to it.
     *
     * @var bool
     */
    protected bool $taxFollow = false;

    /**
     * Whether the cursor's tax line was in view when the quarter was drawn last.
     *
     * @var bool
     */
    protected bool $taxInView = false;

    /**
     * The ФОП's invoices, once loaded.
     *
     * @var array<string, mixed>|null
     */
    public ?array $invoices = null;

    /**
     * The invoices opened, by id.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $invoiceDetails = [];

    /**
     * The list's filter: `all`, `unpaid` or `drafts` (`InvoicesData::FILTERS`).
     *
     * @var string
     */
    public string $filter = 'all';

    /**
     * The selected invoice's id (the list's cursor, and the invoice opened), or null.
     *
     * @var int|null
     */
    public ?int $invoice = null;

    /**
     * The first row shown on the list.
     *
     * @var int
     */
    public int $invoiceOffset = 0;

    /**
     * The first line shown on an invoice.
     *
     * @var int
     */
    public int $invoiceScroll = 0;

    /**
     * The invoice to open once the list is loaded: its number or id (`--open=invoice:…`), or null.
     *
     * @var string|null
     */
    public ?string $seek = null;

    /**
     * The quarters to put the overview's cursor and the range's other end on once it is loaded (a restored place),
     * as pairs of a year and a quarter, or null.
     *
     * @var array{0: array{0: int, 1: int}|null, 1: array{0: int, 1: int}|null}|null
     */
    protected ?array $aim = null;

    /**
     * The place to open the first ФОП chosen on the picker on, or null.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $start = null;

    /**
     * The lines an invoice's page scrolls.
     *
     * @var int
     */
    protected int $invoicePage = 10;

    /**
     * Whether the invoice shown is taller than the body, so it scrolls.
     *
     * @var bool
     */
    protected bool $invoiceScrolls = false;

    /**
     * The help's first line shown.
     *
     * @var int
     */
    public int $helpScroll = 0;

    /**
     * Whether the help is taller than the body, so it scrolls.
     *
     * @var bool
     */
    protected bool $helpScrolls = false;

    /**
     * The receipts' lines a page scrolls.
     *
     * @var int
     */
    protected int $page = 10;

    /**
     * Whether the overview's panel was drawn last, so that `c` has something to switch.
     *
     * @var bool
     */
    protected bool $hasPanel = false;

    /**
     * What is to load next: `overview`, `quarter`, `invoices` or `invoice`, or null.
     *
     * @var string|null
     */
    public ?string $pending = null;

    /**
     * A message for the footer, such as why a read failed.
     *
     * @var string|null
     */
    public ?string $message = null;

    /**
     * Whether the app is to end.
     *
     * @var bool
     */
    public bool $quitting = false;

    /**
     * The exit code, which the app ends with.
     *
     * @var int
     */
    public int $exitCode = 0;

    /**
     * The terminal's size.
     *
     * @var array{0: int, 1: int}
     */
    public array $size = [80, 24];

    /**
     * How the screens are styled, once the terminal is asked.
     *
     * @var Style
     */
    public Style $style;

    /**
     * Whether the terminal is in the app's mode, to restore.
     *
     * @var bool
     */
    protected bool $active = false;

    /**
     * Whether a resize was signalled.
     *
     * @var bool
     */
    protected bool $resized = false;

    /**
     * What the app writes through, or null when it only reads.
     *
     * @var TerminalWriter|null
     */
    protected ?TerminalWriter $writer;

    /**
     * Where a file saved for the person lands.
     *
     * @var TerminalFiles
     */
    protected TerminalFiles $files;

    /**
     * The question asked on the footer, or null.
     *
     * @var FooterQuestion|null
     */
    public ?FooterQuestion $question = null;

    /**
     * What a write did, for the footer, or null.
     *
     * @var string|null
     */
    public ?string $notice = null;

    /**
     * The keys of an invoice's actions, which write.
     *
     * @var array<string, list<string>>
     */
    public const array ACTION_KEYS = [
        'freeze' => ['z'],
        'unfreeze' => ['Z'],
        'send' => ['s'],
        'receipt' => ['p'],
        'cancel' => ['x'],
        'delete' => [Key::BACKSPACE, "\x08", Key::DELETE],
    ];

    /**
     * TerminalApp constructor.
     *
     * @param TerminalSource $source
     * @param Terminal $terminal The prompts' terminal: `AppTerminal`, or `Prompt::fake()`'s in tests.
     * @param OutputInterface $output
     * @param int|null $profile The ФОП to open on, or null for the picker.
     * @param string $theme `auto`, `light` or `dark`.
     * @param bool $ascii
     * @param array<string, string|false> $env The environment (`NO_COLOR`, `TERM`, `COLORTERM`, `PRYTAX_TERMINAL_*`).
     * @param array<string, mixed> $place Where to open (`place()`'s keys, or a part of them, as `--open` gives), on
     *                                    the ФОП, or on the first one chosen on the picker.
     * @param TerminalFiles|null $files Where a file saved for the person lands; as the environment says by default.
     */
    public function __construct(
        protected TerminalSource $source,
        protected Terminal $terminal,
        protected OutputInterface $output,
        ?int $profile = null,
        protected string $theme = 'auto',
        protected bool $ascii = false,
        protected array $env = [],
        protected array $place = [],
        ?TerminalFiles $files = null,
    ) {
        $this->profile = $profile;
        $this->writer = $source instanceof TerminalWriter ? $source : null;
        $this->files = $files ?? TerminalFiles::fromEnvironment($env);
        $this->style = new Style(new Theme(Theme::depthFor($env, $output->isDecorated())), Glyphs::of(Glyphs::asciiFor($ascii, $env)));
    }

    /**
     * Run the app until it quits, and get its exit code.
     *
     * @return int
     * @throws Throwable
     */
    public function run(): int
    {
        $this->profiles = $this->source->profiles();
        $this->terminal->setTty('-icanon -isig -echo -ixon');
        $this->active = true;
        register_shutdown_function($this->restore(...));

        try {
            $this->listen();
            $this->style = $this->styleOf($this->style->theme->depth);

            if ($this->terminal instanceof AppTerminal) {
                $this->terminal->probe();
            }

            $this->write("\e[?1049h\e[?25l\e[?7l\e[2J");
            $this->measure();

            if ($this->profile === null) {
                $this->start = $this->place === [] ? null : $this->place;
                $this->screen = self::Picker;
            } else {
                $this->goTo($this->place);
                $this->pending = 'overview';
            }

            $this->settle();
            $this->draw();

            $watchesSignals = $this->terminal instanceof AppTerminal && function_exists('pcntl_signal');

            while (!$this->quitting) {
                $input = $this->terminal->read();

                if ($this->quitting) {
                    break;
                }

                // The terminal is gone (its input ended, or it stopped answering): end as a hangup would
                if ($this->terminal instanceof AppTerminal && !$this->terminal->alive()) {
                    $this->quit(129);

                    break;
                }

                // A resize is signalled with pcntl; without it, the size is measured on every key and idle moment
                $resized = ($this->resized || !$watchesSignals) && $this->measure();
                $this->resized = false;
                $keys = $input === '' ? [] : Keys::split($input);

                // Nothing typed (or only a terminal's answer)
                if ($keys === []) {
                    if ($resized) {
                        $this->draw();
                    }

                    continue;
                }

                foreach ($keys as $key) {
                    $this->handle($key);

                    if ($this->quitting) {
                        break 2;
                    }
                }

                $this->settle();
                $this->draw();
            }

            return $this->exitCode;
        } finally {
            $this->restore();
        }
    }

    /**
     * Handle a key.
     *
     * @param string $key
     *
     * @return void
     */
    public function handle(string $key): void
    {
        $isQuit = in_array($key, ['q', 'Q', Key::CTRL_C, Key::CTRL_D], true);

        // Too small to draw, nothing is seen: only quitting does anything (a resize is measured on its own)
        if (Frame::isTooSmall(...$this->size)) {
            if ($isQuit) {
                $this->quit();
            }

            return;
        }

        $this->message = $this->notice = null;

        if ($this->question !== null) {
            $this->onQuestion($key);

            return;
        }

        if ($isQuit) {
            $this->quit();

            return;
        }

        // The tabs' keys, on the screens of a ФОП
        if (in_array($key, ['1', '2'], true) && !in_array($this->screen, [self::Help, self::Picker], true)) {
            $this->toTab(array_keys(self::TABS)[(int) $key - 1]);

            return;
        }

        match ($this->screen) {
            self::Help => $this->onHelp($key),
            self::Picker => $this->onPicker($key),
            self::Quarter => $this->onQuarter($key),
            self::Invoices => $this->onInvoices($key),
            self::Invoice => $this->onInvoice($key),
            default => $this->onOverview($key),
        };
    }

    /**
     * Get where the app is, as plain data, which can be written down and given back to `goTo()` (on a restart): the
     * tab, the screen (and the one under the help), each tab's screen, the ФОП, the overview's cursor and range (as
     * quarters, so they survive new data), the chart, the quarters opened, the invoices' filter, the selected invoice,
     * and the scrolls.
     *
     * @return array{
     *     tab: string,
     *     screen: string,
     *     under: string,
     *     tab_screens: array<string, string>,
     *     profile: int|null,
     *     quarter: array{0: int, 1: int}|null,
     *     anchor: array{0: int, 1: int}|null,
     *     offset: int,
     *     chart: string,
     *     opened: list<array{0: int, 1: int}>,
     *     scroll: int,
     *     tax_line: int,
     *     filter: string,
     *     invoice: int|null,
     *     invoice_offset: int,
     *     invoice_scroll: int,
     *     help_scroll: int,
     * }
     */
    public function place(): array
    {
        $quarters = OverviewScreen::quarters($this->overview ?? ['years' => []]);
        $quarterAt = fn (?int $index) => $index !== null && isset($quarters[$index]) ? [$quarters[$index]['year'], $quarters[$index]['quarter']] : null;
        $shown = $this->screen === self::Help ? $this->under : $this->screen;
        $tabScreens = $this->tabScreens;

        if ($shown !== self::Picker) {
            $tabScreens[$this->tab] = $shown;
        }

        return [
            'tab' => $this->tab,
            'screen' => $this->screen,
            'under' => $this->under,
            'tab_screens' => $tabScreens,
            'profile' => $this->profile,
            'quarter' => $quarterAt($this->cursor) ?? $this->aim[0] ?? null,
            'anchor' => $quarterAt($this->anchor) ?? $this->aim[1] ?? null,
            'offset' => $this->offset,
            'chart' => $this->chart,
            'opened' => $this->opened,
            'scroll' => $this->scroll,
            'tax_line' => $this->taxLine,
            'filter' => $this->filter,
            'invoice' => $this->invoice,
            'invoice_offset' => $this->invoiceOffset,
            'invoice_scroll' => $this->invoiceScroll,
            'help_scroll' => $this->helpScroll,
        ];
    }

    /**
     * Go to a place, as `place()` wrote it down or `--open` gives a part of it (the rest as it is), before its data is
     * loaded: the overview's cursor goes to its quarter once the overview is read, an invoice named by `seek` (its
     * number or id) is looked for once the list is read. A value, which isn't one, is left out.
     *
     * @param array<string, mixed> $place
     *
     * @return void
     */
    public function goTo(array $place): void
    {
        $screens = [self::Overview, self::Quarter, self::Invoices, self::Invoice, self::Help];
        $quarter = fn (mixed $value) => is_array($value) && count($value) === 2 && is_int($value[0] ?? null) && is_int($value[1] ?? null) && $value[1] >= 1 && $value[1] <= 4 ? [$value[0], $value[1]] : null;

        if (isset($place['tab_screens']) && is_array($place['tab_screens'])) {
            foreach (self::TABS as $tab => $first) {
                $screen = $place['tab_screens'][$tab] ?? $first;
                $this->tabScreens[$tab] = $this->tabOf((string) $screen) === $tab ? (string) $screen : $first;
            }
        }

        if (in_array($place['screen'] ?? null, $screens, true)) {
            $this->screen = $place['screen'];
            $this->under = in_array($place['under'] ?? null, array_diff($screens, [self::Help]), true) ? $place['under'] : self::Overview;
            $this->tab = $this->tabOf($this->screen === self::Help ? $this->under : $this->screen);
            $this->tabScreens[$this->tab] = $this->screen === self::Help ? $this->under : $this->screen;
        } elseif (isset(self::TABS[$place['tab'] ?? ''])) {
            $this->tab = $place['tab'];
            $this->screen = $this->tabScreens[$this->tab];
        }

        if (array_key_exists('quarter', $place) || array_key_exists('anchor', $place)) {
            $this->aim = [$quarter($place['quarter'] ?? null), $quarter($place['anchor'] ?? null)];
        }

        if (isset($place['opened']) && is_array($place['opened'])) {
            $this->opened = array_values(array_filter(array_map($quarter, $place['opened'])));
        }

        if (in_array($place['chart'] ?? null, ['quarters', 'years'], true)) {
            $this->chart = $place['chart'];
        }

        if (isset(InvoicesData::FILTERS[$place['filter'] ?? ''])) {
            $this->filter = $place['filter'];
        }

        if (is_int($place['invoice'] ?? null)) {
            $this->invoice = $place['invoice'];
        }

        if (is_string($place['seek'] ?? null) && trim($place['seek']) !== '') {
            $this->seek = trim($place['seek']);
        }

        foreach (['offset' => 'offset', 'scroll' => 'scroll', 'tax_line' => 'taxLine', 'invoice_offset' => 'invoiceOffset', 'invoice_scroll' => 'invoiceScroll', 'help_scroll' => 'helpScroll'] as $key => $property) {
            if (is_int($place[$key] ?? null)) {
                $this->{$property} = max(0, $place[$key]);
            }
        }

        // A quarter's screen without its quarters, an invoice's without its invoice: the tab's first screen
        if ($this->tabScreens['overview'] === self::Quarter && $this->opened === []) {
            $this->tabScreens['overview'] = self::Overview;
            $this->screen = $this->screen === self::Quarter ? self::Overview : $this->screen;
            $this->under = $this->under === self::Quarter ? self::Overview : $this->under;
        }

        if ($this->tabScreens['invoices'] === self::Invoice && $this->invoice === null && $this->seek === null) {
            $this->tabScreens['invoices'] = self::Invoices;
            $this->screen = $this->screen === self::Invoice ? self::Invoices : $this->screen;
            $this->under = $this->under === self::Invoice ? self::Invoices : $this->under;
        }
    }

    /**
     * Get the tab a screen is on (the overview's for the picker and the help).
     *
     * @param string $screen
     *
     * @return string
     */
    public function tabOf(string $screen): string
    {
        return in_array($screen, [self::Invoices, self::Invoice], true) ? 'invoices' : 'overview';
    }

    /**
     * Get the frame of the app as it is now: exactly the terminal's rows.
     *
     * @return list<string>
     */
    public function frame(): array
    {
        [$cols, $rows] = $this->size;

        if (Frame::isTooSmall($cols, $rows)) {
            return Frame::tooSmall($cols, $rows, $this->style);
        }

        $width = $cols - 2;
        $footer = $this->footer($width, self::footerLines($rows));
        // A message wider than the footer wraps onto up to four lines, which the body gives up
        $height = Frame::bodyHeight($rows) - ($footer === null ? 0 : substr_count($footer, "\n"));
        $profile = $this->overview['profile'] ?? $this->invoices['profile'] ?? null;
        $title = $profile === null ? 'PryTax' : TerminalText::title($profile);
        $loaded = $this->tab === 'invoices' && $this->invoices !== null ? $this->invoices['loaded_at'] : $this->overview['loaded_at'] ?? null;
        $aside = match (true) {
            $this->pending !== null => trans('terminal.app.loading'),
            $profile !== null && $loaded !== null => trans('terminal.loaded_at', ['time' => TerminalText::of($profile)->moment($loaded)]),
            default => '',
        };
        $screen = $this->screen === self::Help ? $this->under : $this->screen;

        $body = match (true) {
            $this->screen === self::Help => $this->helpLines($width, $height),
            $screen === self::Picker => (new PickerScreen($this->profiles, $this->pick, $this->style))->lines($width, $height),
            $screen === self::Quarter && $this->openedQuarters() !== null => $this->quarterLines($width, $height),
            $screen === self::Overview && $this->overview !== null => $this->overviewLines($width, $height),
            $screen === self::Invoices && $this->invoices !== null => $this->invoicesLines($width, $height),
            $screen === self::Invoice && isset($this->invoiceDetails[$this->invoice]) => $this->invoiceLines($width, $height),
            default => [],
        };

        if ($body === [] && $this->pending !== null) {
            $body = [...array_fill(0, intdiv($height, 2), ''), Cells::center(trans('terminal.app.loading'), $width)];
        }

        // The screen's keys after its body, which tells whether it scrolls
        return Frame::lines($cols, $rows, $title, $aside, array_map(fn (string $line) => ' ' . $line, $body), $footer ?? $this->keys(), $this->style, $this->tabs());
    }

    /**
     * Get the most lines the footer's own lines may take in a window of the rows: four, or more where the body keeps
     * at least five lines beside them (a long question or a file's path, which is never cut).
     *
     * @param int $rows
     *
     * @return int
     */
    public static function footerLines(int $rows): int
    {
        return max(4, Frame::bodyHeight($rows) - 4);
    }

    /**
     * Get the footer's own lines, joined by a newline: the question asked, or a message (why something failed, what a
     * write did; a path broken at its `/` where it is wider than a line) wrapped onto up to the lines given; or null
     * for the screen's keys.
     *
     * @param int $width
     * @param int $most The most lines it may take.
     *
     * @return string|null
     */
    protected function footer(int $width, int $most = 4): ?string
    {
        if ($this->question !== null) {
            return $this->question->line($width, $this->style, $most);
        }

        if ($this->message === null && $this->notice === null) {
            return null;
        }

        $mark = $this->message !== null ? $this->style->color('!', 'danger') : $this->style->color($this->style->glyphs->dot, 'success');
        $lines = $this->style->flow([[(string) ($this->message ?? $this->notice)]], max(1, $width - 2), 0);

        if (count($lines) > $most) {
            $lines = [...array_slice($lines, 0, $most - 1), $this->style->truncate(implode(' ', array_slice($lines, $most - 1)), $width - 2)];
        }

        return implode("\n", array_map(fn (string $line, int $index) => ($index === 0 ? $mark : ' ') . ' ' . $line, $lines, array_keys($lines)));
    }

    /**
     * Get the tabs of the header, once a ФОП is open: each with its key and name, the one shown marked.
     *
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    protected function tabs(): array
    {
        if ($this->profile === null) {
            return [];
        }

        $tabs = [];

        foreach (array_keys(self::TABS) as $index => $tab) {
            $tabs[] = [(string) ($index + 1), trans("terminal.app.tabs.$tab"), $tab === $this->tab];
        }

        return $tabs;
    }

    /**
     * Restore the terminal, once: the colours, the line wrap, the cursor, the screen before the app, the tty's mode
     * and the signals' handlers.
     *
     * @return void
     */
    public function restore(): void
    {
        if (!$this->active) {
            return;
        }

        $this->active = false;

        try {
            $this->write("\e[0m\e[?2026l\e[?7h\e[?25h\e[?1049l");
        } catch (Throwable) {
            // The terminal is gone: there is nothing left to restore on it
        } finally {
            try {
                $this->terminal->restoreTty();
            } catch (Throwable) {
                // As above
            }

            if ($this->terminal instanceof AppTerminal && function_exists('pcntl_signal')) {
                foreach ([SIGWINCH, SIGTERM, SIGHUP, SIGINT] as $signal) {
                    pcntl_signal($signal, SIG_DFL);
                }
            }
        }
    }

    /**
     * Handle a key on the overview.
     *
     * @param string $key
     *
     * @return void
     */
    protected function onOverview(string $key): void
    {
        $page = max(1, Frame::bodyHeight($this->size[1]) - 2);

        match (true) {
            in_array($key, [Key::UP, Key::UP_ARROW, 'k', Key::CTRL_P], true) => $this->move(-1),
            in_array($key, [Key::DOWN, Key::DOWN_ARROW, 'j', Key::CTRL_N], true) => $this->move(1),
            $key === Key::PAGE_UP => $this->move(-$page),
            $key === Key::PAGE_DOWN => $this->move($page),
            Key::oneOf([Key::HOME], $key) !== null, $key === 'g' => $this->move(-PHP_INT_MAX >> 1),
            Key::oneOf([Key::END], $key) !== null, $key === 'G' => $this->move(PHP_INT_MAX >> 1),
            in_array($key, ['K', Key::SHIFT_UP], true) => $this->move(-1, true),
            in_array($key, ['J', Key::SHIFT_DOWN], true) => $this->move(1, true),
            $key === Key::ESCAPE => $this->anchor = null,
            in_array($key, [Key::ENTER, "\r", Key::RIGHT, Key::RIGHT_ARROW, 'l'], true) => $this->open(),
            $key === 'c' => $this->chart = $this->chart === 'quarters' ? 'years' : 'quarters',
            $key === '+' => $this->newReceipt(),
            $key === 'f' && count($this->profiles) > 1 => $this->toPicker(),
            $key === 'r' => $this->reload(),
            $key === '?' => $this->help(),
            default => null,
        };
    }

    /**
     * Handle a key on the list of invoices: ↑/↓ (k/j, Ctrl+P/N), PgUp/PgDn, Home/End (g/G) move; Tab (Shift+Tab back)
     * switches the filter; Enter, → or l open the invoice; `n` a new invoice; `f` the picker, `r` reload, `?` help.
     *
     * @param string $key
     *
     * @return void
     */
    protected function onInvoices(string $key): void
    {
        $page = max(1, Frame::bodyHeight($this->size[1]) - 3);

        match (true) {
            in_array($key, [Key::UP, Key::UP_ARROW, 'k', Key::CTRL_P], true) => $this->moveInvoice(-1),
            in_array($key, [Key::DOWN, Key::DOWN_ARROW, 'j', Key::CTRL_N], true) => $this->moveInvoice(1),
            $key === Key::PAGE_UP => $this->moveInvoice(-$page),
            $key === Key::PAGE_DOWN => $this->moveInvoice($page),
            Key::oneOf([Key::HOME], $key) !== null, $key === 'g' => $this->moveInvoice(-PHP_INT_MAX >> 1),
            Key::oneOf([Key::END], $key) !== null, $key === 'G' => $this->moveInvoice(PHP_INT_MAX >> 1),
            $key === Key::TAB => $this->cycleFilter(1),
            $key === Key::SHIFT_TAB => $this->cycleFilter(-1),
            in_array($key, [Key::ENTER, "\r", Key::RIGHT, Key::RIGHT_ARROW, 'l'], true) => $this->openInvoice(),
            $key === 'n' => $this->newInvoice(),
            $key === '+' => $this->newReceipt(),
            $key === 'f' && count($this->profiles) > 1 => $this->toPicker(),
            $key === 'r' => $this->reload(),
            $key === '?' => $this->help(),
            default => null,
        };
    }

    /**
     * Handle a key on an invoice: ↑/↓ (k/j, Ctrl+P/N), PgUp/PgDn or Space, Home/End (g/G) scroll it; Esc, ← or h back
     * to the list; `z`, `Z`, `s`, `x` and Backspace/Delete its status's writes (`ask()`); `d` its PDF (`savePdf()`);
     * `r` reload, `?` help.
     *
     * @param string $key
     *
     * @return void
     */
    protected function onInvoice(string $key): void
    {
        match (true) {
            in_array($key, [Key::UP, Key::UP_ARROW, 'k', Key::CTRL_P], true) => $this->invoiceScroll = max(0, $this->invoiceScroll - 1),
            in_array($key, [Key::DOWN, Key::DOWN_ARROW, 'j', Key::CTRL_N], true) => $this->invoiceScroll++,
            $key === Key::PAGE_UP => $this->invoiceScroll = max(0, $this->invoiceScroll - $this->invoicePage),
            in_array($key, [Key::PAGE_DOWN, Key::SPACE], true) => $this->invoiceScroll += $this->invoicePage,
            Key::oneOf([Key::HOME], $key) !== null, $key === 'g' => $this->invoiceScroll = 0,
            Key::oneOf([Key::END], $key) !== null, $key === 'G' => $this->invoiceScroll = PHP_INT_MAX >> 1,
            in_array($key, [Key::ESCAPE, Key::LEFT, Key::LEFT_ARROW, 'h'], true) => $this->screen = self::Invoices,
            $key === 'd' => $this->savePdf(),
            $key === 'r' => $this->reload(),
            $key === '?' => $this->help(),
            default => $this->ask($key),
        };
    }

    /**
     * Handle a key on a quarter: ↑/↓ (k/j, Ctrl+P/N), PgUp/PgDn or Space, Home/End (g/G) scroll its receipts (or the
     * whole body); Tab and Shift+Tab move the tax lines' cursor; `p`, `P`, `u`, `D` its taxes' and declaration's
     * writes; `+` a receipt; Esc, ←, h or Backspace back; `r` reload, `?` help.
     *
     * @param string $key
     *
     * @return void
     */
    protected function onQuarter(string $key): void
    {
        match (true) {
            in_array($key, [Key::UP, Key::UP_ARROW, 'k', Key::CTRL_P], true) => $this->scroll = max(0, $this->scroll - 1),
            in_array($key, [Key::DOWN, Key::DOWN_ARROW, 'j', Key::CTRL_N], true) => $this->scroll++,
            $key === Key::PAGE_UP => $this->scroll = max(0, $this->scroll - $this->page),
            in_array($key, [Key::PAGE_DOWN, Key::SPACE], true) => $this->scroll += $this->page,
            Key::oneOf([Key::HOME], $key) !== null, $key === 'g' => $this->scroll = 0,
            Key::oneOf([Key::END], $key) !== null, $key === 'G' => $this->scroll = PHP_INT_MAX >> 1,
            in_array($key, [Key::ESCAPE, Key::LEFT, Key::LEFT_ARROW, 'h', Key::BACKSPACE], true) => $this->screen = self::Overview,
            $key === Key::TAB => $this->moveTaxLine(1),
            $key === Key::SHIFT_TAB => $this->moveTaxLine(-1),
            $key === 'p' => $this->payLine(),
            $key === 'P' => $this->payAll(),
            $key === 'u' => $this->undoLine(),
            $key === 'D' => $this->fileDeclaration(),
            $key === '+' => $this->newReceipt(),
            $key === 'r' => $this->reload(),
            $key === '?' => $this->help(),
            default => null,
        };
    }

    /**
     * Handle a key on the picker.
     *
     * @param string $key
     *
     * @return void
     */
    protected function onPicker(string $key): void
    {
        $last = max(0, count($this->profiles) - 1);

        match (true) {
            in_array($key, [Key::UP, Key::UP_ARROW, 'k', Key::CTRL_P], true) => $this->pick = max(0, $this->pick - 1),
            in_array($key, [Key::DOWN, Key::DOWN_ARROW, 'j', Key::CTRL_N], true) => $this->pick = min($last, $this->pick + 1),
            Key::oneOf([Key::HOME], $key) !== null => $this->pick = 0,
            Key::oneOf([Key::END], $key) !== null => $this->pick = $last,
            in_array($key, [Key::ENTER, "\r", Key::RIGHT, Key::RIGHT_ARROW, 'l'], true) => $this->choose(),
            in_array($key, [Key::ESCAPE, Key::LEFT, Key::LEFT_ARROW, 'h'], true) && $this->overview !== null => $this->screen = $this->tabScreens[$this->tab],
            $key === '?' => $this->help(),
            default => null,
        };
    }

    /**
     * Handle a key on the help: Esc, `?`, Enter, ← or h close it; ↑/↓, k/j, PgUp/PgDn, Space, Home/End and g/G scroll
     * it, where it is taller than the body.
     *
     * @param string $key
     *
     * @return void
     */
    protected function onHelp(string $key): void
    {
        $page = max(1, Frame::bodyHeight($this->size[1]) - 1);

        match (true) {
            in_array($key, [Key::ESCAPE, '?', Key::ENTER, "\r", Key::LEFT, Key::LEFT_ARROW, 'h'], true) => $this->screen = $this->under,
            in_array($key, [Key::UP, Key::UP_ARROW, 'k', Key::CTRL_P], true) => $this->helpScroll = max(0, $this->helpScroll - 1),
            in_array($key, [Key::DOWN, Key::DOWN_ARROW, 'j', Key::CTRL_N], true) => $this->helpScroll++,
            $key === Key::PAGE_UP => $this->helpScroll = max(0, $this->helpScroll - $page),
            in_array($key, [Key::PAGE_DOWN, Key::SPACE], true) => $this->helpScroll += $page,
            Key::oneOf([Key::HOME], $key) !== null, $key === 'g' => $this->helpScroll = 0,
            Key::oneOf([Key::END], $key) !== null, $key === 'G' => $this->helpScroll = PHP_INT_MAX >> 1,
            default => null,
        };
    }

    /**
     * Move the cursor by the step, extending the range or dropping it.
     *
     * @param int $step
     * @param bool $extend
     *
     * @return void
     */
    protected function move(int $step, bool $extend = false): void
    {
        $count = count(OverviewScreen::quarters($this->overview ?? ['years' => []]));

        if ($count === 0) {
            return;
        }

        if ($extend) {
            $this->anchor ??= $this->cursor;
        } else {
            $this->anchor = null;
        }

        $this->cursor = max(0, min($count - 1, $this->cursor + $step));

        if ($this->anchor === $this->cursor) {
            $this->anchor = null;
        }
    }

    /**
     * Open the selection: its quarters, oldest first, loading those not loaded yet.
     *
     * @return void
     */
    protected function open(): void
    {
        $quarters = OverviewScreen::quarters($this->overview ?? ['years' => []]);

        if ($quarters === []) {
            return;
        }

        $selection = array_reverse(OverviewScreen::selection($this->cursor, $this->anchor));
        $this->opened = array_values(array_map(fn (int $index) => [$quarters[$index]['year'], $quarters[$index]['quarter']], $selection));
        $this->scroll = $this->taxLine = $this->taxOffset = 0;
        $this->screen = self::Quarter;

        if ($this->openedQuarters() === null) {
            $this->pending = 'quarter';
        }
    }

    /**
     * Open the picker on the ФОП shown.
     *
     * @return void
     */
    protected function toPicker(): void
    {
        $index = array_search($this->profile, array_column($this->profiles, 'id'), true);
        $this->pick = $index === false ? 0 : $index;
        $this->tabScreens[$this->tab] = $this->screen;
        $this->screen = self::Picker;
    }

    /**
     * Choose the picker's ФОП, and load its overview (unless it is the one shown).
     *
     * @return void
     */
    protected function choose(): void
    {
        $chosen = $this->profiles[$this->pick]['id'] ?? null;

        if ($chosen === null) {
            return;
        }

        if ($chosen === $this->profile && $this->overview !== null) {
            $this->screen = $this->tabScreens[$this->tab];

            return;
        }

        // Another ФОП opens on its tab's first screen, or, the first chosen, where the app was asked to open
        $this->profile = $chosen;
        $this->overview = $this->invoices = null;
        $this->quarters = $this->invoiceDetails = [];
        $this->cursor = $this->offset = $this->invoiceOffset = 0;
        $this->anchor = $this->invoice = null;
        $this->tabScreens = self::TABS;
        $this->screen = $this->tabScreens[$this->tab];

        if ($this->start !== null) {
            $this->goTo($this->start);
            $this->start = null;
        }

        $this->pending = 'overview';
    }

    /**
     * Show a tab, on the screen it was left on, loading what it needs.
     *
     * @param string $tab
     *
     * @return void
     */
    protected function toTab(string $tab): void
    {
        if ($tab === $this->tab) {
            return;
        }

        $this->tabScreens[$this->tab] = $this->screen;
        $this->tab = $tab;
        $this->screen = $this->tabScreens[$tab];
        $this->pending ??= $this->needed();
    }

    /**
     * Move the list's cursor by the step, over the invoices the filter shows.
     *
     * @param int $step
     *
     * @return void
     */
    protected function moveInvoice(int $step): void
    {
        $ids = array_column(InvoicesData::shown($this->invoices ?? ['years' => []], $this->filter), 'id');

        if ($ids === []) {
            return;
        }

        $this->invoice = $ids[max(0, min(count($ids) - 1, $this->invoiceIndex() + $step))];
    }

    /**
     * Switch the list's filter to the next one (or the one before), keeping the selected invoice where it is shown.
     *
     * @param int $step
     *
     * @return void
     */
    protected function cycleFilter(int $step): void
    {
        $filters = array_keys(InvoicesData::FILTERS);
        $index = (int) array_search($this->filter, $filters, true);
        $this->filter = $filters[($index + $step + count($filters)) % count($filters)];
        $this->invoiceOffset = 0;
        $this->keepSelection();
    }

    /**
     * Open the selected invoice, loading it unless it is loaded.
     *
     * @return void
     */
    protected function openInvoice(): void
    {
        if ($this->invoice === null || InvoicesData::shown($this->invoices ?? ['years' => []], $this->filter) === []) {
            return;
        }

        $this->screen = self::Invoice;
        $this->invoiceScroll = 0;
        $this->pending ??= $this->needed();
    }

    /**
     * Get the selected invoice's index among those the filter shows (0 when it isn't shown).
     *
     * @return int
     */
    protected function invoiceIndex(): int
    {
        $index = array_search($this->invoice, array_column(InvoicesData::shown($this->invoices ?? ['years' => []], $this->filter), 'id'), true);

        return $index === false ? 0 : $index;
    }

    /**
     * Keep the selection on an invoice the filter shows: the first, where the selected one isn't (unless it is open).
     *
     * @return void
     */
    protected function keepSelection(): void
    {
        $ids = array_column(InvoicesData::shown($this->invoices ?? ['years' => []], $this->filter), 'id');

        if (!in_array($this->invoice, $ids, true) && !($this->screen === self::Invoice && $this->invoice !== null)) {
            $this->invoice = $ids[0] ?? null;
        }
    }

    /**
     * Read the data again: the overview, and the quarters, the invoices and the invoice open.
     *
     * @return void
     */
    protected function reload(): void
    {
        if ($this->profile === null) {
            return;
        }

        $this->quarters = $this->invoiceDetails = [];
        $this->invoices = null;
        $this->pending = 'overview';
    }

    /**
     * Open the help over the screen.
     *
     * @return void
     */
    protected function help(): void
    {
        $this->under = $this->screen;
        $this->screen = self::Help;
        $this->helpScroll = 0;
    }

    /**
     * End the app.
     *
     * @param int $code
     *
     * @return void
     */
    protected function quit(int $code = 0): void
    {
        $this->quitting = true;
        $this->exitCode = $code;
    }

    /**
     * Load what is pending, showing the «loading» line meanwhile: the overview (keeping the cursor's quarter), then
     * what the screen shown needs (`needed()`): the quarters open, the invoices, the invoice open. A refusal is said on
     * the footer (and a screen, which can't be read, goes back), but the session ended (the integration turned off
     * meanwhile) ends the app: the terminal is restored and the command says why.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function settle(): void
    {
        while ($this->pending !== null && !$this->quitting) {
            $this->draw();
            $pending = $this->pending;

            try {
                match ($pending) {
                    'overview' => $this->loadOverview(),
                    'invoices' => $this->loadInvoices(),
                    'invoice' => $this->invoiceDetails[(int) $this->invoice] = $this->source->invoice((int) $this->profile, (int) $this->invoice),
                    default => $this->loadQuarters(),
                };

                $this->pending = $this->needed();
            } catch (SessionEnded $ended) {
                throw $ended;
            } catch (TerminalException $exception) {
                $this->pending = null;
                $this->message = trans('terminal.app.error', ['message' => $exception->getMessage()]);

                match ($pending) {
                    'quarter' => $this->screen = self::Overview,
                    'invoice' => $this->screen = self::Invoices,
                    'invoices' => [$this->tab, $this->screen, $this->tabScreens] = ['overview', self::Overview, self::TABS],
                    default => null,
                };
            }
        }
    }

    /**
     * Get what the screen shown needs, which isn't loaded yet: the overview, the quarters open, the invoices, the
     * invoice open; or null.
     *
     * @return string|null
     */
    protected function needed(): ?string
    {
        $screen = $this->screen === self::Help ? $this->under : $this->screen;

        return match (true) {
            $this->profile === null || $screen === self::Picker => null,
            $this->overview === null => 'overview',
            $screen === self::Quarter && $this->openedQuarters() === null => 'quarter',
            in_array($screen, [self::Invoices, self::Invoice], true) && $this->invoices === null => 'invoices',
            $screen === self::Invoice && $this->invoice !== null && !isset($this->invoiceDetails[$this->invoice]) => 'invoice',
            default => null,
        };
    }

    /**
     * Load the overview of the ФОП, keeping the cursor on its quarter (or putting it, and the range's other end, on
     * the quarters of a restored place).
     *
     * @return void
     * @throws TerminalException
     */
    protected function loadOverview(): void
    {
        $before = OverviewScreen::quarters($this->overview ?? ['years' => []])[$this->cursor] ?? null;
        [$aim, $aimAnchor] = $this->aim ?? [$before === null ? null : [$before['year'], $before['quarter']], null];
        $this->overview = $this->source->overview((int) $this->profile);
        $this->aim = null;
        $quarters = OverviewScreen::quarters($this->overview);
        $this->anchor = null;
        $this->cursor = 0;

        foreach ($quarters as $index => $quarter) {
            if ($aim !== null && $quarter['year'] === $aim[0] && $quarter['quarter'] === $aim[1]) {
                $this->cursor = $index;
            }

            if ($aimAnchor !== null && $quarter['year'] === $aimAnchor[0] && $quarter['quarter'] === $aimAnchor[1]) {
                $this->anchor = $index;
            }
        }

        if ($this->anchor === $this->cursor) {
            $this->anchor = null;
        }
    }

    /**
     * Load the quarters opened, which aren't loaded.
     *
     * @return void
     * @throws TerminalException
     */
    protected function loadQuarters(): void
    {
        foreach ($this->opened as [$year, $quarter]) {
            $this->quarters["$year-$quarter"] ??= $this->source->quarter((int) $this->profile, $year, $quarter);
        }
    }

    /**
     * Load the ФОП's invoices, keeping the selection (or finding the invoice asked for by its number or id, which it
     * then opens, showing every status where its filter wouldn't show it).
     *
     * @return void
     * @throws TerminalException
     */
    protected function loadInvoices(): void
    {
        $this->invoices = $this->source->invoices((int) $this->profile);

        if ($this->seek !== null) {
            $seek = $this->seek;
            $this->seek = null;
            $found = InvoicesData::find($this->invoices, $seek);

            if ($found === null) {
                $this->message = trans('terminal.errors.no_invoice', ['invoice' => $seek]);
                $this->screen = $this->tabScreens['invoices'] = self::Invoices;
            } else {
                $this->invoice = $found['id'];
                $this->filter = in_array($found['status'], InvoicesData::FILTERS[$this->filter], true) ? $this->filter : 'all';
            }
        }

        if ($this->screen === self::Invoice && !in_array($this->invoice, array_column(InvoicesData::shown($this->invoices, 'all'), 'id'), true)) {
            $this->screen = self::Invoices;
        }

        $this->keepSelection();
    }

    /**
     * Get the quarters opened, oldest first, or null while any isn't loaded.
     *
     * @return list<array<string, mixed>>|null
     */
    public function openedQuarters(): ?array
    {
        $quarters = array_map(fn (array $key) => $this->quarters["$key[0]-$key[1]"] ?? null, $this->opened);

        return $quarters === [] || in_array(null, $quarters, true) ? null : $quarters;
    }

    /**
     * Get the overview's body, keeping its scroll.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function overviewLines(int $width, int $height): array
    {
        $screen = new OverviewScreen($this->overview, $this->cursor, $this->anchor, $this->chart, $this->offset, $this->style);
        $lines = $screen->lines($width, $height);
        $this->offset = $screen->offset;
        $this->hasPanel = $screen->hasPanel;

        return $lines;
    }

    /**
     * Get the list of invoices' body, keeping its scroll.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function invoicesLines(int $width, int $height): array
    {
        $screen = new InvoicesScreen($this->invoices, $this->filter, $this->invoiceIndex(), $this->invoiceOffset, $this->style);
        $lines = $screen->lines($width, $height);
        $this->invoiceOffset = $screen->offset;

        return $lines;
    }

    /**
     * Get an invoice's body, keeping its scroll in range.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function invoiceLines(int $width, int $height): array
    {
        $screen = new InvoiceScreen($this->invoiceDetails[(int) $this->invoice], $this->invoiceScroll, $this->style);
        $lines = $screen->lines($width, $height);
        $this->invoiceScroll = $screen->offset;
        $this->invoicePage = $screen->page;
        $this->invoiceScrolls = $screen->scrolls;

        return $lines;
    }

    /**
     * Get the help's body, keeping its scroll in range.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function helpLines(int $width, int $height): array
    {
        $screen = new HelpScreen($this->style, count($this->profiles) > 1, $this->helpScroll, $this->writes());
        $lines = $screen->lines($width, $height);
        $this->helpScroll = $screen->offset;
        $this->helpScrolls = $screen->scrolls;

        return $lines;
    }

    /**
     * Get a quarter's body, keeping its scroll in range.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function quarterLines(int $width, int $height): array
    {
        $screen = new QuarterScreen($this->openedQuarters(), $this->scroll, $this->style, $this->taxLine, $this->taxOffset, $this->taxFollow);
        $lines = $screen->lines($width, $height);
        $this->scroll = $screen->offset;
        $this->page = $screen->page;
        $this->taxLine = $screen->taxLine;
        $this->taxOffset = $screen->taxOffset;
        $this->taxInView = $screen->taxInView;
        $this->taxFollow = false;

        return $lines;
    }

    /**
     * Get the footer's keys of the screen shown, each with its priority.
     *
     * @return list<array{0: string, 1: string, 2: int}>
     */
    protected function keys(): array
    {
        $glyphs = $this->style->glyphs;
        $key = fn (string $name) => trans("terminal.app.keys.$name");
        $arrows = $glyphs->ascii ? 'up/down' : $glyphs->up . $glyphs->down;
        $common = [['r', $key('reload'), 2], ['?', $key('help'), 7], ['q', $key('quit'), 8]];

        return match ($this->screen) {
            self::Help => array_values(array_filter([
                $this->helpScrolls ? [$arrows, $key('scroll'), 5] : null,
                ['esc', $key('close'), 9],
                ['q', $key('quit'), 8],
            ])),
            self::Picker => array_values(array_filter([
                [$arrows, $key('move'), 5],
                ['enter', $key('choose'), 9],
                $this->overview !== null ? ['esc', $key('back'), 6] : null,
                ['?', $key('help'), 7],
                ['q', $key('quit'), 8],
            ])),
            self::Quarter => array_values(array_filter([[$arrows, $key('scroll'), 5], ['esc', $key('back'), 9], ...$this->taxKeys(), $this->receiptKey(), ...$common])),
            self::Invoices => array_values(array_filter([
                [$arrows, $key('move'), 5],
                ['tab', $key('filter'), 6],
                InvoicesData::shown($this->invoices ?? ['years' => []], $this->filter) !== [] ? ['enter', $key('open'), 9] : null,
                $this->writes() && ($this->invoices['can_create'] ?? false) ? ['n', $key('new'), 6] : null,
                $this->receiptKey(),
                count($this->profiles) > 1 ? ['f', $key('profile'), 4] : null,
                ...$common,
            ])),
            self::Invoice => array_values(array_filter([
                $this->invoiceScrolls ? [$arrows, $key('scroll'), 5] : null,
                ['esc', $key('back'), 9],
                ...$this->actionKeys(),
                $this->source instanceof TerminalFileSource && in_array('pdf', $this->invoiceDetails[(int) $this->invoice]['actions'] ?? [], true) ? ['d', $key('pdf'), 6] : null,
                ...$common,
            ])),
            default => array_values(array_filter([
                [$arrows, $key('move'), 5],
                ['J/K', $key('range'), 3],
                ['enter', $key('open'), 9],
                $this->receiptKey(),
                $this->hasPanel ? ['c', $key('chart'), 1] : null,
                count($this->profiles) > 1 ? ['f', $key('profile'), 4] : null,
                ...$common,
            ])),
        };
    }

    /**
     * Determine whether the app may write: through a writer, while the integration allows changes (as last read).
     *
     * @return bool
     */
    protected function writes(): bool
    {
        return $this->writer !== null && $this->writer->allowsWrites();
    }

    /**
     * Get the footer's keys of the open invoice's writes, which its status allows, while changes are allowed.
     *
     * @return list<array{0: string, 1: string, 2: int}>
     */
    protected function actionKeys(): array
    {
        $actions = $this->invoiceDetails[(int) $this->invoice]['actions'] ?? [];

        if (!$this->writes()) {
            return [];
        }

        $keys = [];

        foreach (self::ACTION_KEYS as $action => $pressed) {
            if (in_array($action, $actions, true)) {
                $keys[] = [$action === 'delete' ? 'del' : $pressed[0], trans("terminal.app.keys.$action"), 6];
            }
        }

        return $keys;
    }

    /**
     * Get the footer's keys of the quarter's tax lines: Tab where there are several; and, while changes are allowed,
     * those which can work: `p` on a line which can be marked paid and `u` on a payment which can be undone (the
     * line in view, the role allowing it), and on one quarter `P` while it has unpaid lines and `D` while its
     * declaration can be marked submitted.
     *
     * @return list<array{0: string, 1: string, 2: int}>
     */
    protected function taxKeys(): array
    {
        $quarters = $this->openedQuarters() ?? [];
        $lines = QuarterScreen::taxLinesOf($quarters);
        $keys = count($lines) > 1 ? [['tab', trans('terminal.app.keys.tax_line'), 4]] : [];

        if (!$this->writes()) {
            return $keys;
        }

        $line = $lines[$this->taxLine] ?? null;
        $can = $line === null ? [] : ($this->quarterOf($line)['can'] ?? []);

        if ($line !== null && $this->taxInView && QuarterTaxes::payable($line) && ($can[$line['status'] === 'sent' ? 'confirm' : 'pay'] ?? false)) {
            $keys[] = ['p', trans('terminal.app.keys.pay'), 6];
        }

        if ($line !== null && $this->taxInView && QuarterTaxes::undoable($line) && ($can['undo'] ?? false)) {
            $keys[] = ['u', trans('terminal.app.keys.undo'), 6];
        }

        if (count($quarters) === 1) {
            if (QuarterTaxes::unpaid($quarters[0]) !== [] && ($quarters[0]['can']['pay'] ?? false)) {
                $keys[] = ['P', trans('terminal.app.keys.pay_all'), 3];
            }

            if (QuarterTaxes::fileable($quarters[0]) && ($quarters[0]['can']['file'] ?? false)) {
                $keys[] = ['D', trans('terminal.app.keys.file'), 3];
            }
        }

        return $keys;
    }

    /**
     * Get the footer's key of a receipt without an invoice (`+`), while changes are allowed and the role may record
     * one, or null.
     *
     * @return array{0: string, 1: string, 2: int}|null
     */
    protected function receiptKey(): ?array
    {
        return $this->writes() && ($this->overview['can_receive'] ?? false) ? ['+', trans('terminal.app.keys.receipt'), 6] : null;
    }

    /**
     * Ask, on the footer, the write the key stands for on the open invoice, where its status allows it: freeze,
     * unfreeze, cancel, delete (yes or no) or sent (a date, today filled in), or a receipt's form (`newReceipt()`);
     * without changes allowed, say where an owner allows them instead.
     *
     * @param string $key
     *
     * @return void
     */
    protected function ask(string $key): void
    {
        $action = array_find_key(self::ACTION_KEYS, fn (array $pressed) => in_array($key, $pressed, true));
        $invoice = $this->invoiceDetails[(int) $this->invoice] ?? null;

        if ($action === null || $invoice === null) {
            return;
        }

        if (!in_array($action, $invoice['actions'], true)) {
            // The status allows it, the role doesn't: said, as `n`, `p` and `+` say it; the status doesn't: said why
            if (!in_array($action, $invoice['status_actions'] ?? [], true)) {
                $this->message = self::whyNot($action, $invoice);
            } elseif ($this->writes()) {
                $this->message = $this->roleRefuses($action === 'receipt' ? 'receipt' : 'change_invoice');
            }

            return;
        }

        if (!$this->writes()) {
            $this->message = trans('terminal.errors.read_only');

            return;
        }

        if ($action === 'receipt') {
            $this->newReceipt((int) $invoice['id']);

            return;
        }

        $text = InvoiceText::of($invoice['profile']);
        $name = trans(match (true) {
            $invoice['status'] !== 'draft' => 'terminal.app.ask.invoice',
            $invoice['is_preview'] && $invoice['number'] !== null => 'terminal.app.ask.draft_next',
            default => 'terminal.app.ask.draft',
        }, ['number' => $text->number($invoice)]);
        $question = trans("terminal.app.ask.$action", ['invoice' => $name]);
        $path = "profiles/$this->profile/invoices/{$invoice['id']}";
        $then = fn (?string $date) => $this->writeAction($action, $invoice, match ($action) {
            'delete' => ['DELETE', $path, null],
            'send' => ['POST', "$path/send", ['sent_at' => $date]],
            default => ['POST', "$path/$action", null],
        }, $date);

        $this->question = $action === 'send'
            ? FooterQuestion::date($question, $invoice['today'], $then)
            : FooterQuestion::confirm($question, $then);
    }

    /**
     * Get why the invoice's status doesn't allow the write, in one line, as the API's rules are
     * (`InvoicePolicy`, `InvoiceLifecycle`): freeze and delete a draft only; unfreeze a ready invoice without receipts
     * (one with receipts, of any status, is refused for them);
     * mark a ready one sent; cancel a ready or sent one without receipts (else delete them, or cancel it in the web app,
     * moving them to the invoice that replaces it); a receipt for a frozen one with something outstanding.
     *
     * @param string $action A key of `ACTION_KEYS`.
     * @param array<string, mixed> $invoice As `InvoiceData` gives it.
     *
     * @return string
     */
    public static function whyNot(string $action, array $invoice): string
    {
        $status = trans("terminal.invoices.status.{$invoice['status']}");
        $receipts = Decimal::of((string) ($invoice['received'] ?? '0'))->isPositive() || (($invoice['receipts'] ?? []) !== []);
        $key = match (true) {
            // A sent (or paid) one with receipts: they are what keeps it frozen, as the API refuses a ready one for them
            $action === 'unfreeze' && ($invoice['status'] === 'ready' || $receipts) => 'unfreeze_receipts',
            $action === 'cancel' && in_array($invoice['status'], ['ready', 'sent'], true) && $receipts => 'cancel_receipts',
            $action === 'receipt' && ($invoice['outstanding'] ?? null) !== null => 'receipt_paid',
            default => $action,
        };

        return trans("terminal.app.why_not.$key", ['status' => $status]);
    }

    /**
     * Handle a key of the footer's question: a yes does its write, a no leaves it; a date refused stays asked.
     *
     * @param string $key
     *
     * @return void
     * @throws SessionEnded
     */
    protected function onQuestion(string $key): void
    {
        $question = $this->question;
        $answer = $question->handle($key);

        if ($answer === null) {
            return;
        }

        $this->question = null;

        if ($answer[0] === 'yes') {
            ($question->then)($answer[1]);
        }
    }

    /**
     * Write an invoice's action through the API: done, say it and read the list and the invoice again (a deleted
     * draft's neighbour selected); refused, say why on the footer, nothing changed. The session ended ends the app.
     *
     * @param string $action
     * @param array<string, mixed> $invoice
     * @param array{0: string, 1: string, 2: array<string, mixed>|null} $request
     * @param string|null $date
     *
     * @return void
     * @throws SessionEnded
     */
    protected function writeAction(string $action, array $invoice, array $request, ?string $date): void
    {
        try {
            $answer = $this->writer->write(...$request);
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        if (!$answer->ok()) {
            $this->message = trans('terminal.app.refused', ['message' => NewInvoice::refusalOf($answer)]);

            return;
        }

        $text = InvoiceText::of($invoice['profile']);
        $number = is_string($answer->data()['number'] ?? null) ? $answer->data()['number'] : $text->fullNumber($invoice);

        if ($action === 'delete') {
            $ids = array_column(InvoicesData::shown($this->invoices ?? ['years' => []], $this->filter), 'id');
            $index = (int) array_search($invoice['id'], $ids, true);
            $this->invoice = $ids[$index + 1] ?? $ids[$index - 1] ?? null;
            $this->screen = $this->tabScreens['invoices'] = self::Invoices;
        }

        $this->afterWrite();
        $this->notice = trans("terminal.app.done.$action", ['number' => $number, 'date' => $text->text->date($date)]);
    }

    /**
     * Read again what a write of an invoice changes: the list and the invoices opened (the overview shows none of an
     * invoice's figures; a receipt's write will read it too).
     *
     * @return void
     */
    protected function afterWrite(): void
    {
        $this->invoices = null;
        $this->invoiceDetails = [];
        $this->pending ??= $this->needed();
    }

    /**
     * Ask a new invoice's form (`NewInvoiceForm`) on the normal screen, and come back to the list: the draft created
     * selected and said, a refusal said, nothing said when it was cancelled. Without changes allowed, or a role that
     * may create one, say so instead.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function newInvoice(): void
    {
        if ($this->invoices === null || $this->writer === null || $this->profile === null) {
            return;
        }

        if (!$this->writes()) {
            $this->message = trans('terminal.errors.read_only');

            return;
        }

        if (!($this->invoices['can_create'] ?? false)) {
            $this->message = $this->roleRefuses('create_invoice');

            return;
        }

        try {
            $new = $this->writer->newInvoice($this->profile);
            [, $answer] = $this->inForm(fn () => (new NewInvoiceForm($new))->run());
        } catch (FormCancelled) {
            return;
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        if (!$answer->ok()) {
            $this->message = trans('terminal.app.refused', ['message' => NewInvoice::refusalOf($answer)]);

            return;
        }

        $data = (array) $answer->data();
        $this->invoice = (int) $data['id'];
        $this->filter = in_array('draft', InvoicesData::FILTERS[$this->filter], true) ? $this->filter : 'all';
        $this->afterWrite();
        $this->notice = trans('terminal.app.done.created', ['number' => InvoiceText::draftNumber($data['number_preview'] ?? null)]);
    }

    /**
     * Ask a receipt's form (`NewReceiptForm`) on the normal screen: of the invoice (`p` on it), or without an invoice
     * (`+` on the overview, a quarter or the list); then come back to the same place and read again everything the
     * receipt changes (the overview, the quarters, the list, the invoice: its receipts, what is left, its status),
     * saying what was recorded (and the invoice marked paid, where the receipt pays it); a refusal said, nothing said
     * when it was cancelled. Without changes allowed, or a role that may record one, say so instead.
     *
     * @param int|null $invoice The invoice's id, or null for a receipt without an invoice.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function newReceipt(?int $invoice = null): void
    {
        if ($this->overview === null || $this->writer === null || $this->profile === null) {
            return;
        }

        if (!$this->writes()) {
            $this->message = trans('terminal.errors.read_only');

            return;
        }

        if ($invoice === null && !($this->overview['can_receive'] ?? false)) {
            $this->message = $this->roleRefuses('receipt');

            return;
        }

        try {
            $receipts = $this->writer->newReceipt($this->profile);
            $given = $invoice === null ? [] : ['invoice' => $receipts->invoice((string) $invoice)];
            [, $answer] = $this->inForm(fn () => (new NewReceiptForm($receipts, $given))->run());
        } catch (FormCancelled) {
            return;
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        if (!$answer->ok()) {
            $this->message = trans('terminal.app.refused', ['message' => NewInvoice::refusalOf($answer)]);

            return;
        }

        $this->reload();
        $this->receiptPaid($receipts, $answer);
    }

    /**
     * Mark the invoice, which the recorded receipt pays in full, paid, and say on the footer what was recorded, and the
     * invoice marked paid; or, where marking it is refused, that it isn't, and why.
     *
     * @param NewReceipt $receipts
     * @param ApiAnswer $answer The recorded receipt's answer.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function receiptPaid(NewReceipt $receipts, ApiAnswer $answer): void
    {
        $receipt = (array) $answer->data();
        $coverage = $answer->body['meta']['invoice'] ?? null;
        $number = is_array($coverage) ? (string) ($coverage['number'] ?? $coverage['id']) : '';

        try {
            $paid = $receipts->markPaid($answer);
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = $receipts->recorded($receipt, null) . ' ' . trans('terminal.receipt.not_marked', ['number' => $number, 'message' => $exception->getMessage()]);

            return;
        }

        if ($paid !== null && !$paid->ok()) {
            $this->message = $receipts->recorded($receipt, null) . ' ' . trans('terminal.receipt.not_marked', ['number' => $number, 'message' => NewInvoice::refusalOf($paid)]);

            return;
        }

        $this->notice = $receipts->recorded($receipt, $paid === null ? null : $number);
    }

    /**
     * Move the tax lines' cursor by the step, round from the last to the first and back, and scroll it into view.
     *
     * @param int $step
     *
     * @return void
     */
    protected function moveTaxLine(int $step): void
    {
        $count = count(QuarterScreen::taxLinesOf($this->openedQuarters() ?? []));

        if ($count === 0) {
            return;
        }

        $this->taxLine = (($this->taxLine + $step) % $count + $count) % $count;
        $this->taxFollow = true;
    }

    /**
     * Get the quarter (as loaded) a tax line belongs to.
     *
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>
     */
    protected function quarterOf(array $line): array
    {
        return $this->quarters["{$line['quarter']['year']}-{$line['quarter']['quarter']}"] ?? ($this->openedQuarters() ?? [[]])[0];
    }

    /**
     * Get the cursor's tax line and its quarter, where the app may write them; else say on the footer why not (no
     * lines, changes not allowed) and get null.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    protected function cursorTaxLine(): ?array
    {
        $line = QuarterScreen::taxLinesOf($this->openedQuarters() ?? [])[$this->taxLine] ?? null;

        if ($line === null || $this->writer === null || $this->profile === null) {
            $this->message = trans('terminal.taxes.no_lines');

            return null;
        }

        if (!$this->writes()) {
            $this->message = trans('terminal.errors.read_only');

            return null;
        }

        // Asked of a line out of view, the body is scrolled to it; the question names it all the same
        $this->taxFollow = true;

        return [$line, $this->quarterOf($line)];
    }

    /**
     * Get the one quarter open, where the app may write it; in a range, or without changes allowed, say so on the
     * footer and get null.
     *
     * @param string $key The key pressed, which a range's message names.
     *
     * @return array<string, mixed>|null
     */
    protected function oneQuarter(string $key): ?array
    {
        $quarters = $this->openedQuarters() ?? [];

        if ($this->writer === null || $this->profile === null || $quarters === []) {
            return null;
        }

        if (!$this->writes()) {
            $this->message = trans('terminal.errors.read_only');

            return null;
        }

        if (count($quarters) > 1) {
            $this->message = trans('terminal.taxes.one_quarter', ['key' => $key]);

            return null;
        }

        return $quarters[0];
    }

    /**
     * Ask, on the footer, the cursor's tax line paid (a date: today, or a sent payment's own date), from the account
     * taxes are paid from (chosen on a form where several are listed, none primary): an unpaid line, or a sent payment;
     * a paid or failed line, or one the role may not pay, says why instead.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function payLine(): void
    {
        [$line, $quarter] = $this->cursorTaxLine() ?? [null, null];

        if ($line === null) {
            return;
        }

        if (!QuarterTaxes::payable($line)) {
            $this->message = trans(match ($line['status']) {
                'paid' => 'terminal.taxes.already_paid',
                'failed' => 'terminal.taxes.failed_line',
                default => 'terminal.taxes.quarter_payment',
            });

            return;
        }

        $isSent = $line['status'] === 'sent';

        if (!($quarter['can'][$isSent ? 'confirm' : 'pay'] ?? false)) {
            $this->message = $this->roleRefuses('tax_pay');

            return;
        }

        try {
            $taxes = $this->writer->taxes((int) $this->profile);
            $account = $isSent ? null : $this->taxAccount($taxes);
        } catch (FormCancelled) {
            return;
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        $text = TerminalText::of($quarter['profile']);
        $said = QuarterTaxes::describe($line, $text, $this->style);

        $this->question = FooterQuestion::date(
            QuarterTaxes::payQuestion($line, $account, $text, $this->style),
            $isSent && $line['paid_at'] !== null ? (string) $line['paid_at'] : (string) $quarter['today'],
            fn (?string $date) => $this->taxWrite(fn () => $taxes->pay($line, (string) $date, $account), trans('terminal.taxes.paid', ['line' => $said, 'date' => $text->date($date)])),
        );
    }

    /**
     * Ask, on the footer, every unpaid line of the one quarter open paid (a date, today), after a summary (how many,
     * the sums per tax, the account); then record them one by one, stopping at the first refusal, and say how many
     * were recorded and which was refused. The data is read again either way.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function payAll(): void
    {
        $quarter = $this->oneQuarter('P');

        if ($quarter === null) {
            return;
        }

        $text = TerminalText::of($quarter['profile']);
        $lines = QuarterTaxes::unpaid($quarter);

        if ($lines === []) {
            $this->message = trans('terminal.taxes.nothing_unpaid', ['quarter' => $text->quarter((int) $quarter['quarter'], (int) $quarter['year'])]);

            return;
        }

        if (!($quarter['can']['pay'] ?? false)) {
            $this->message = $this->roleRefuses('tax_pay');

            return;
        }

        try {
            $taxes = $this->writer->taxes((int) $this->profile);
            $account = $this->taxAccount($taxes);
        } catch (FormCancelled) {
            return;
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        $this->question = FooterQuestion::date(QuarterTaxes::payAllQuestion($quarter, $lines, $account, $text), (string) $quarter['today'], function (?string $date) use ($taxes, $lines, $account, $text, $quarter) {
            // Many requests take a moment
            $this->notice = trans('terminal.taxes.writing', ['count' => count($lines)]);
            $this->draw();
            $this->notice = null;
            $done = $taxes->payAll($lines, (string) $date, $account);
            $this->reload();
            $left = $this->stillToPay($taxes, $quarter);

            if ($done['refused'] === null) {
                $this->notice = trim(trans('terminal.taxes.paid_all', ['count' => count($lines), 'totals' => QuarterTaxes::totals($lines, $text), 'date' => $text->date($date)]) . ' ' . $left);

                return;
            }

            $this->message = trim(trans('terminal.taxes.paid_some', [
                'done' => count($done['recorded']),
                'count' => count($lines),
                'line' => QuarterTaxes::describe($done['refused']['line'], $text, $this->style),
                'message' => $done['refused']['message'],
            ]) . ' ' . $left);
        });
    }

    /**
     * Ask, on the footer, the cursor's payment undone (deleted, as the web app's «Видалити платіж»); an unpaid line,
     * a payment allocated to a whole quarter, or a role which may not delete one, says why instead.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function undoLine(): void
    {
        [$line, $quarter] = $this->cursorTaxLine() ?? [null, null];

        if ($line === null) {
            return;
        }

        if (!QuarterTaxes::undoable($line)) {
            $this->message = trans($line['kind'] === 'payment' ? 'terminal.taxes.quarter_payment' : 'terminal.taxes.not_paid_yet');

            return;
        }

        if (!($quarter['can']['undo'] ?? false)) {
            $this->message = $this->roleRefuses('tax_undo');

            return;
        }

        try {
            $taxes = $this->writer->taxes((int) $this->profile);
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        $text = TerminalText::of($quarter['profile']);
        $said = QuarterTaxes::describe($line, $text, $this->style);

        $this->question = FooterQuestion::confirm(
            QuarterTaxes::undoQuestion($line, $text, $this->style),
            fn () => $this->taxWrite(fn () => $taxes->undo($line), trans('terminal.taxes.undone', ['line' => $said])),
        );
    }

    /**
     * Ask, on the footer, the one quarter's declaration submitted (a date, today), saying that the quarter then locks;
     * a quarter not over yet, a declaration submitted or accepted already (which the API doesn't take back), or a role
     * which may not change it, says why instead.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function fileDeclaration(): void
    {
        $quarter = $this->oneQuarter('D');

        if ($quarter === null) {
            return;
        }

        $text = TerminalText::of($quarter['profile']);
        $why = QuarterTaxes::whyNotFileable($quarter, $text);

        if ($why !== null) {
            $this->message = $why;

            return;
        }

        if (!($quarter['can']['file'] ?? false)) {
            $this->message = $this->roleRefuses('declaration');

            return;
        }

        try {
            $taxes = $this->writer->taxes((int) $this->profile);
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        $name = $text->quarter((int) $quarter['quarter'], (int) $quarter['year']);

        // It can't be taken back: only `y` does it
        $this->question = FooterQuestion::date(
            QuarterTaxes::fileQuestion($quarter, $text),
            (string) $quarter['today'],
            fn (?string $date) => $this->taxWrite(fn () => $taxes->file($quarter, (string) $date), trans('terminal.taxes.filed', ['quarter' => $name, 'date' => $text->date($date)])),
            true,
        );
    }

    /**
     * Get the account the quarter's taxes are paid from: the primary one, the only one, or none; where several are
     * listed and none is primary, the one chosen on a form (a cancelled form throws `FormCancelled`).
     *
     * @param QuarterTaxes $taxes
     *
     * @return array{id: int, name: string, currency: string, primary: bool}|null
     * @throws TerminalException
     * @throws FormCancelled
     */
    protected function taxAccount(QuarterTaxes $taxes): ?array
    {
        $accounts = $taxes->accounts();

        if (!QuarterTaxes::choosesAccount($accounts)) {
            return $taxes->account(null, $accounts);
        }

        $options = [];

        foreach ($accounts as $account) {
            $options[$account['id']] = "{$account['name']} · {$account['currency']}";
        }

        $chosen = $this->inForm(fn () => (new FormSelect(trans('terminal.taxes.choose_account'), $options))->prompt());

        return $taxes->account((string) $chosen, $accounts);
    }

    /**
     * Write a quarter's tax or declaration through the API: done, read everything again and say what was done;
     * refused, say why on the footer, nothing changed. The session ended ends the app.
     *
     * @param Closure(): ApiAnswer $write
     * @param string $done What was done, for the footer.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function taxWrite(Closure $write, string $done): void
    {
        try {
            $answer = $write();
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        if (!$answer->ok()) {
            $this->message = trans('terminal.app.refused', ['message' => NewInvoice::refusalOf($answer)]);

            return;
        }

        $this->reload();
        $this->notice = $done;
    }

    /**
     * Save the open invoice's PDF (R5), read through the source, under its own file name: run by the launcher, into the
     * run's outbox, then hand over (the place kept beside it, the app ended with exit code 75, the terminal restored as
     * a quit restores it); otherwise into the folder the app runs in (or `storage/app/terminal/saved/`), never over a
     * file, said with its full path. A draft says to freeze it first; a refusal is one line on the footer.
     *
     * @return void
     * @throws SessionEnded
     */
    protected function savePdf(): void
    {
        $invoice = $this->invoiceDetails[(int) $this->invoice] ?? null;

        if ($invoice === null || $this->profile === null || !$this->source instanceof TerminalFileSource) {
            return;
        }

        if ($invoice['status'] === 'draft') {
            $this->message = trans('terminal.pdf.draft');

            return;
        }

        if (!in_array('pdf', $invoice['actions'], true)) {
            $this->message = trans('terminal.pdf.none');

            return;
        }

        // The PDF may be rendered again first, which takes a moment
        $this->notice = trans('terminal.pdf.reading');
        $this->draw();
        $this->notice = null;

        try {
            $answer = $this->source->invoicePdf($this->profile, (int) $invoice['id']);

            if (!$answer->ok() || $answer->file === null) {
                $this->message = trans('terminal.app.refused', ['message' => NewInvoice::refusalOf($answer)]);

                return;
            }

            $name = TerminalFiles::nameOf($answer->file['name'] ?? null, $invoice['file_name'] ?? (($invoice['number'] ?? 'invoice') . '.pdf'));
            $path = $this->files->save($name, $answer->file['bytes']);

            if ($this->files->handsOver()) {
                $this->files->keepResume($this->place());
                $this->quit(TerminalFiles::HANDOVER);

                return;
            }
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException $exception) {
            $this->message = trans('terminal.app.refused', ['message' => $exception->getMessage()]);

            return;
        }

        $this->notice = $this->files->fellBack === null
            ? trans('terminal.pdf.saved', ['path' => $path])
            : trans('terminal.pdf.saved_fallback', ['folder' => $this->files->fellBack, 'path' => $path]);
    }

    /**
     * Say that the terminal user's role doesn't allow a write, naming the role as the overview read it.
     *
     * @param string $what As `TerminalText::roleRefuses()` takes it.
     *
     * @return string
     */
    protected function roleRefuses(string $what): string
    {
        return TerminalText::roleRefuses($what, is_string($this->overview['role'] ?? null) ? $this->overview['role'] : null);
    }

    /**
     * Say what is still to pay for the quarter after its taxes were paid, read afresh; nothing where it can't be read.
     *
     * @param QuarterTaxes $taxes
     * @param array<string, mixed> $quarter The quarter as it was before.
     *
     * @return string
     * @throws SessionEnded
     */
    protected function stillToPay(QuarterTaxes $taxes, array $quarter): string
    {
        try {
            $after = $taxes->quarter((int) $quarter['year'], (int) $quarter['quarter']);
        } catch (SessionEnded $ended) {
            throw $ended;
        } catch (TerminalException) {
            return '';
        }

        return QuarterTaxes::stillToPay($after, TerminalText::of($after['profile']));
    }

    /**
     * Leave the full screen for a form of Laravel Prompts on the normal screen, and take it back after, however the
     * form ends (finished, cancelled, refused, the terminal gone, the app ending): the tty in its mode before the app
     * for the form but for its signals' keys and its echo (`-isig -echo`, between the prompts too), so the Ctrl+C key is
     * a byte, which cancels the form only, while a SIGINT signal (as SIGTERM and SIGHUP) still ends the app: the form
     * is cancelled at once, nothing written, and the app quits with 130. The form is drawn in the app's colour depth and
     * glyphs (`FormOutput`: no colour as the app has none, ASCII with `--ascii`). The terminal is watched meanwhile as
     * on a screen (`FormTerminal`): gone, the form is cancelled, nothing written, and the loop ends the app with 129.
     * Then the app's tty mode, the alternate screen, the cursor hidden, the line wrap off, the size measured anew (a
     * resize meanwhile) and the whole frame drawn.
     *
     * @template TResult
     *
     * @param Closure(): TResult $form
     *
     * @return TResult
     * @throws FormCancelled
     */
    protected function inForm(Closure $form): mixed
    {
        $terminal = $this->terminal instanceof AppTerminal ? $this->terminal : null;
        $this->write("\e[0m\e[?2026l\e[?7h\e[?25h\e[?1049l");
        $this->terminal->restoreTty();

        // Ctrl+C typed is a key for the whole form (`FormTerminal` keeps it so between the prompts), never a SIGINT
        if ($terminal !== null) {
            try {
                $terminal->setTty('-isig -echo');
            } catch (Throwable) {
                // The terminal is gone: the form's first read cancels it
            }
        }

        try {
            return FormPrompts::run($form, $this->terminal, fn () => $this->quitting, $this->style->theme->depth !== Theme::NoColor, $this->style->glyphs->ascii);
        } finally {
            // A prompt cancelled by an exception may still be held: its destructor restores the tty, so it goes first
            gc_collect_cycles();

            try {
                $this->terminal->setTty('-icanon -isig -echo -ixon');
            } catch (Throwable) {
                // The terminal is gone: the loop ends the app
            }

            $this->write("\e[?1049h\e[?25l\e[?7l\e[2J");
            $this->measure();
            $this->resized = false;
        }
    }

    /**
     * Get the style at the depth, in the scheme the theme names or the terminal's background tells.
     *
     * @param string $depth
     *
     * @return Style
     */
    protected function styleOf(string $depth): Style
    {
        $scheme = Theme::schemeFor($this->theme, $this->env, null);
        $asked = strtolower($this->theme) !== 'auto' || in_array(strtolower(trim((string) ($this->env['PRYTAX_TERMINAL_THEME'] ?? ''))), ['light', 'dark'], true);

        if (!$asked && $depth !== Theme::NoColor && $this->terminal instanceof AppTerminal) {
            $scheme = Theme::schemeFor($this->theme, $this->env, $this->terminal->background());
        }

        return new Style(new Theme($depth, $scheme), $this->style->glyphs);
    }

    /**
     * Listen for the signals, with `pcntl`: a resize redraws, `SIGTERM`, `SIGHUP` and `SIGINT` end the app (which
     * restores the terminal on its way out).
     *
     * @return void
     */
    protected function listen(): void
    {
        if (!$this->terminal instanceof AppTerminal || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGWINCH, function (): void {
            $this->resized = true;
        });

        foreach ([SIGTERM => 143, SIGHUP => 129, SIGINT => 130] as $signal => $code) {
            pcntl_signal($signal, fn () => $this->quit($code));
        }

        $this->terminal->timeout = 1.0;
    }

    /**
     * Measure the terminal, and tell if its size changed.
     *
     * @return bool
     */
    protected function measure(): bool
    {
        $this->terminal->initDimensions();
        $size = [max(1, $this->terminal->cols()), max(1, $this->terminal->lines())];
        $changed = $size !== $this->size;
        $this->size = $size;

        return $changed;
    }

    /**
     * Draw the frame: from the home position, each line at its row, cleared to its end where it is shorter.
     *
     * @return void
     */
    protected function draw(): void
    {
        $cols = $this->size[0];
        $frame = "\e[?2026h";

        foreach ($this->frame() as $index => $line) {
            $frame .= "\e[" . ($index + 1) . ';1H' . $line . "\e[0m" . (Cells::width($line) < $cols ? "\e[K" : '');
        }

        $this->write($frame . "\e[?2026l");
    }

    /**
     * Write to the terminal, as it is.
     *
     * @param string $text
     *
     * @return void
     */
    protected function write(string $text): void
    {
        $this->output->write($text, false, OutputInterface::OUTPUT_RAW);
    }
}
