<?php

namespace PryTax\Console\Terminal;

use Laravel\Prompts\Key;
use Laravel\Prompts\Terminal;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Class TerminalApp.
 *
 * The full-screen app of `prytax:terminal`: its state (the screen, the ФОП, the cursor and range, the chart, the
 * scroll), its keys, and its loop over the terminal's keys. It runs on the alternate screen with the cursor hidden
 * and the line wrap off, draws whole frames (`Frame`, exactly the terminal's rows) from the home position with each
 * line cleared to its end, re-measures and redraws on a resize (on `SIGWINCH` with `pcntl`, else on every key and
 * idle moment), loads the overview at start and each quarter when it is opened (keeping what was loaded until `r`)
 * with a «loading» line meanwhile, and **always restores the terminal** (the cursor, the screen, the line wrap, the
 * tty's mode) on quit, Ctrl+C, an exception, `SIGTERM`, `SIGHUP` and `SIGINT`.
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
     * What is to load next: `overview` or `quarter`, or null.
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
     * TerminalApp constructor.
     *
     * @param TerminalSource $source
     * @param Terminal $terminal The prompts' terminal: `AppTerminal`, or `Prompt::fake()`'s in tests.
     * @param OutputInterface $output
     * @param int|null $profile The ФОП to open on, or null for the picker.
     * @param string $theme `auto`, `light` or `dark`.
     * @param bool $ascii
     * @param array<string, string|false> $env The environment (`NO_COLOR`, `TERM`, `COLORTERM`, `PRYTAX_TERMINAL_*`).
     */
    public function __construct(
        protected TerminalSource $source,
        protected Terminal $terminal,
        protected OutputInterface $output,
        ?int $profile = null,
        protected string $theme = 'auto',
        protected bool $ascii = false,
        protected array $env = []
    ) {
        $this->profile = $profile;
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
                $this->screen = self::Picker;
            } else {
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
        $this->message = null;

        if (in_array($key, ['q', 'Q', Key::CTRL_C, Key::CTRL_D], true)) {
            $this->quit();

            return;
        }

        match ($this->screen) {
            self::Help => $this->onHelp($key),
            self::Picker => $this->onPicker($key),
            self::Quarter => $this->onQuarter($key),
            default => $this->onOverview($key),
        };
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

        $height = Frame::bodyHeight($rows);
        $width = $cols - 2;
        $profile = $this->overview['profile'] ?? null;
        $title = $profile === null ? 'PryTax' : TerminalText::title($profile);
        $aside = match (true) {
            $this->pending !== null => trans('terminal.app.loading'),
            $profile !== null => trans('terminal.loaded_at', ['time' => TerminalText::of($profile)->moment($this->overview['loaded_at'])]),
            default => '',
        };
        $screen = $this->screen === self::Help ? $this->under : $this->screen;

        $body = match (true) {
            $this->screen === self::Help => $this->helpLines($width, $height),
            $screen === self::Picker => (new PickerScreen($this->profiles, $this->pick, $this->style))->lines($width, $height),
            $screen === self::Quarter && $this->openedQuarters() !== null => $this->quarterLines($width, $height),
            $screen === self::Overview && $this->overview !== null => $this->overviewLines($width, $height),
            default => [],
        };

        if ($body === [] && $this->pending !== null) {
            $body = [...array_fill(0, intdiv($height, 2), ''), Cells::center(trans('terminal.app.loading'), $width)];
        }

        $keys = $this->message !== null
            ? [[$this->style->color('!', 'danger'), $this->message, 9]]
            : $this->keys();

        return Frame::lines($cols, $rows, $title, $aside, array_map(fn (string $line) => ' ' . $line, $body), $keys, $this->style);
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
            $key === 'f' && count($this->profiles) > 1 => $this->toPicker(),
            $key === 'r' => $this->reload(),
            $key === '?' => $this->help(),
            default => null,
        };
    }

    /**
     * Handle a key on a quarter.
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
            in_array($key, [Key::ESCAPE, Key::LEFT, Key::LEFT_ARROW, 'h'], true) && $this->overview !== null => $this->screen = self::Overview,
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
        $this->scroll = 0;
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

        $this->screen = self::Overview;

        if ($chosen === $this->profile && $this->overview !== null) {
            return;
        }

        $this->profile = $chosen;
        $this->overview = null;
        $this->quarters = [];
        $this->cursor = $this->offset = 0;
        $this->anchor = null;
        $this->pending = 'overview';
    }

    /**
     * Read the data again: the overview, and the quarters open.
     *
     * @return void
     */
    protected function reload(): void
    {
        if ($this->profile === null) {
            return;
        }

        $this->quarters = [];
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
     * Load what is pending, showing the «loading» line meanwhile: the overview (keeping the cursor's quarter), and
     * the quarters open, when a quarter is shown. A refusal is said on the footer, but the session ended (the
     * integration turned off meanwhile) ends the app: the terminal is restored and the command says why.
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
                if ($pending === 'overview') {
                    $this->loadOverview();
                    $this->pending = $this->screen === self::Quarter && $this->openedQuarters() === null ? 'quarter' : null;
                } else {
                    foreach ($this->opened as [$year, $quarter]) {
                        $this->quarters["$year-$quarter"] ??= $this->source->quarter((int) $this->profile, $year, $quarter);
                    }

                    $this->pending = null;
                }
            } catch (SessionEnded $ended) {
                throw $ended;
            } catch (TerminalException $exception) {
                $this->pending = null;
                $this->message = trans('terminal.app.error', ['message' => $exception->getMessage()]);

                if ($pending === 'quarter') {
                    $this->screen = self::Overview;
                }
            }
        }
    }

    /**
     * Load the overview of the ФОП, keeping the cursor on its quarter.
     *
     * @return void
     * @throws TerminalException
     */
    protected function loadOverview(): void
    {
        $before = OverviewScreen::quarters($this->overview ?? ['years' => []])[$this->cursor] ?? null;
        $this->overview = $this->source->overview((int) $this->profile);
        $quarters = OverviewScreen::quarters($this->overview);
        $this->anchor = null;
        $this->cursor = 0;

        foreach ($quarters as $index => $quarter) {
            if ($before !== null && $quarter['year'] === $before['year'] && $quarter['quarter'] === $before['quarter']) {
                $this->cursor = $index;
            }
        }
    }

    /**
     * Get the quarters opened, oldest first, or null while any isn't loaded.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function openedQuarters(): ?array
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
     * Get the help's body, keeping its scroll in range.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function helpLines(int $width, int $height): array
    {
        $screen = new HelpScreen($this->style, count($this->profiles) > 1, $this->helpScroll);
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
        $screen = new QuarterScreen($this->openedQuarters(), $this->scroll, $this->style);
        $lines = $screen->lines($width, $height);
        $this->scroll = $screen->offset;
        $this->page = $screen->page;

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
            self::Quarter => [[$arrows, $key('scroll'), 5], ['esc', $key('back'), 9], ...$common],
            default => array_values(array_filter([
                [$arrows, $key('move'), 5],
                ['J/K', $key('range'), 3],
                ['enter', $key('open'), 9],
                $this->hasPanel ? ['c', $key('chart'), 1] : null,
                count($this->profiles) > 1 ? ['f', $key('profile'), 4] : null,
                ...$common,
            ])),
        };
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
