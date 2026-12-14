<?php

namespace PryTax\Console\Terminal;

use Laravel\Prompts\Terminal;
use Throwable;

/**
 * Class AppTerminal.
 *
 * The prompts' terminal for the full-screen app: a read waits only a while (so the app re-measures and redraws on
 * time, and a signal is handled), the size is measured anew each time (`stty size`; Symfony's size stays the one in
 * `COLUMNS`/`LINES`, which the console set at start), and the background colour is asked of the terminal with a guard:
 * the query is followed by a request for the device attributes, which every terminal answers, so a terminal that
 * doesn't know the query is not waited for long, and its answer never reaches the app as keys.
 *
 * It also tells when the terminal is gone: its input ended or failed (`gone`), or, for a terminal that answers the
 * device attributes (at start, or any time later: a slow link's answer comes after the start-up wait), it stopped
 * answering them (`alive()`): while it is silent it is asked again and again, and it is gone only after a long
 * silence with neither a key nor an answer. A `docker exec` keeps the container's pseudo-terminal open after its
 * client was killed or its window closed, so neither an end of input nor a hangup ever comes there, and only the
 * silence tells.
 *
 * The silence is watched the same way while the app has left its full screen for a form (`FormTerminal` asks
 * `alive()` after each read), so a form left behind ends as a screen does. The terminal's answers to the device
 * attributes arrive on the same input as the person's typing, so a read takes them out (`read()` never returns one):
 * also an answer split across two reads (its start is held back until its rest comes) or glued to a typed key, and an
 * Esc that may be an awaited answer's first byte is given a moment for the rest, so it is never taken for the Esc key.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class AppTerminal extends Terminal
{
    /**
     * How long the terminal may stay silent (no key, no answer) before it is asked for its device attributes, and
     * then how often it is asked again while it stays silent, in seconds: an idle app asks about this often, and a
     * lost answer is made up for by the next.
     *
     * @var float
     */
    public const float PROBE_AFTER = 10.0;

    /**
     * How long the terminal may stay silent before it is asked for the last time, in seconds: when that ask isn't
     * answered either (`ANSWER_WITHIN`), the terminal counts as gone. A slow link or a busy machine answers one of
     * the asks well within it. It is the last resort for a process left without its window (`./start terminal`
     * stops its own run at once on a signal).
     *
     * @var float
     */
    public const float GIVE_UP_AFTER = 30.0;

    /**
     * How long the answer to the last ask is waited for, in seconds.
     *
     * @var float
     */
    public const float ANSWER_WITHIN = 5.0;

    /**
     * How long the rest of an awaited answer is waited for when a read ends with what may be its start (an Esc, or
     * `ESC [`), in seconds: a lone Esc is a key, given out once nothing follows.
     *
     * @var float
     */
    public const float REST_WITHIN = 0.5;

    /**
     * An answer to the device attributes (`ESC [ ? 62 ; 22 c`).
     *
     * @var string
     */
    protected const string ANSWER = '/\e\[\?[0-9;]*c/';

    /**
     * The measured columns and rows, or null before measuring.
     *
     * @var array{0: int, 1: int}|null
     */
    protected ?array $size = null;

    /**
     * Whether the terminal's input ended or failed: the terminal is gone.
     *
     * @var bool
     */
    public bool $gone = false;

    /**
     * Whether the terminal ever answered the device attributes (`ESC [ c`), so its silence later means it's gone.
     *
     * @var bool
     */
    public bool $answers = false;

    /**
     * Whether the device attributes were asked already.
     *
     * @var bool
     */
    protected bool $asked = false;

    /**
     * When the terminal last sent anything (a key or an answer), in seconds.
     *
     * @var float
     */
    protected float $heard;

    /**
     * When the device attributes were last asked while nothing came, or null; an ask before the terminal was last
     * heard doesn't count.
     *
     * @var float|null
     */
    protected ?float $probed = null;

    /**
     * When the device attributes were asked and no answer came since, or null: an answer is awaited for `probeAfter`
     * after an ask (a late one, over a slow link, too).
     *
     * @var float|null
     */
    protected ?float $awaited = null;

    /**
     * The start of an answer to the device attributes a read ended with, held back until its rest comes.
     *
     * @var string
     */
    protected string $held = '';

    /**
     * AppTerminal constructor.
     *
     * @param float $timeout How long a read waits for a key, in seconds, before it gives up with an empty string.
     * @param resource $input The terminal's input.
     * @param resource $output The terminal's output, for the queries.
     * @param float $probeAfter How long the terminal may stay silent before it is asked (again) for its device attributes.
     * @param float $giveUpAfter How long the terminal may stay silent before it is asked for the last time.
     * @param float $answerWithin How long the answer to the last ask is waited for.
     */
    public function __construct(
        public float $timeout = 0.25,
        protected mixed $input = STDIN,
        protected mixed $output = STDOUT,
        public float $probeAfter = self::PROBE_AFTER,
        public float $giveUpAfter = self::GIVE_UP_AFTER,
        public float $answerWithin = self::ANSWER_WITHIN,
    ) {
        parent::__construct();
        $this->heard = microtime(true);
    }

    /**
     * Get a terminal for a plain command's form on a real terminal (stdin and stdout), watched as the app's screens
     * are: the device attributes asked once now, with the tty raw for the moment and as it was after.
     *
     * @param float $timeout How long a read waits for a key, in seconds.
     *
     * @return self
     */
    public static function watching(float $timeout = 1.0): self
    {
        $terminal = new self($timeout);

        try {
            $terminal->setTty('-icanon -isig -echo');
            $terminal->probe();
        } catch (Throwable) {
            // Without a tty's modes it isn't asked, so it is never given up on
        } finally {
            $terminal->restoreTty();
        }

        return $terminal;
    }

    /**
     * Read what the terminal sent, without its answers to the device attributes (which tell that it `answers` and is
     * there), or an empty string when nothing else came in time (or a signal came), or when the input ended or failed:
     * then the terminal is `gone`.
     *
     * @return string
     */
    public function read(): string
    {
        if ($this->gone) {
            return '';
        }

        $read = [$this->input];
        $write = $except = null;
        $timeout = min($this->timeout, $this->untilProbe());
        $seconds = (int) floor($timeout);
        $ready = @stream_select($read, $write, $except, $seconds, (int) (($timeout - $seconds) * 1_000_000));

        if ($ready === false) {
            // A signal interrupts the wait as well: only a closed input is gone
            $this->gone = !is_resource($this->input) || feof($this->input);

            return '';
        }

        if ($ready === 0) {
            return '';
        }

        $input = @fread($this->input, 1024);

        if ($input === false || $input === '') {
            $this->gone = true;

            return '';
        }

        $input = $this->held . $input;
        $this->held = '';

        // An awaited answer split right after its Esc (or `ESC [`): its rest is given a moment, a lone Esc is a key
        if ($this->awaited !== null && microtime(true) - $this->awaited < $this->probeAfter && preg_match('/\e\[?$/', $input)) {
            $input .= $this->more(self::REST_WITHIN);
        }

        $this->heard = microtime(true);

        // Any answer to the device attributes, also one later than the start-up wait, tells that the terminal answers
        if (preg_match(self::ANSWER, $input)) {
            $this->answers = true;
            $this->awaited = null;
            $input = (string) preg_replace(self::ANSWER, '', $input);
        }

        // The start of an answer whose rest is still to come (never a key) is held back for the next read
        if (preg_match('/\e\[\?[0-9;]*$/', $input, $match, PREG_OFFSET_CAPTURE)) {
            $this->held = $match[0][0];
            $input = substr($input, 0, $match[0][1]);
        }

        return $input;
    }

    /**
     * Get what the terminal sends within a while, or an empty string.
     *
     * @param float $timeout In seconds.
     *
     * @return string
     */
    protected function more(float $timeout): string
    {
        $read = [$this->input];
        $write = $except = null;
        $seconds = (int) floor($timeout);

        if (!@stream_select($read, $write, $except, $seconds, (int) (($timeout - $seconds) * 1_000_000))) {
            return '';
        }

        return (string) @fread($this->input, 1024);
    }

    /**
     * Tell if the terminal is still there: its input hasn't ended and, when it ever answered the device attributes, it
     * answers them still. Call it between reads: after a silence of `probeAfter` it asks them, and again every
     * `probeAfter` while nothing comes; the ask made after a silence of `giveUpAfter` is the last, and the terminal
     * is gone when nothing came `answerWithin` after it.
     *
     * @return bool
     */
    public function alive(): bool
    {
        if ($this->gone || !$this->answers) {
            return !$this->gone;
        }

        $now = microtime(true);

        if ($now - $this->heard < $this->probeAfter) {
            return true;
        }

        $asked = $this->probed !== null && $this->probed >= $this->heard;

        if ($asked && $this->wasLastAsk() && $now - $this->probed >= $this->answerWithin) {
            $this->gone = true;
        } elseif (!$asked || (!$this->wasLastAsk() && $now - $this->probed >= $this->probeAfter)) {
            $this->probed = $now;
            $this->awaited = $now;

            if (@fwrite($this->output, "\e[c") === false || !@fflush($this->output)) {
                $this->gone = true;
            }
        }

        return !$this->gone;
    }

    /**
     * Tell if the latest ask, made since the terminal was last heard, was the last one: made after a silence of
     * `giveUpAfter`.
     *
     * @return bool
     */
    protected function wasLastAsk(): bool
    {
        return $this->probed !== null && $this->probed - $this->heard >= $this->giveUpAfter;
    }

    /**
     * Measure the terminal anew.
     *
     * @return void
     */
    public function initDimensions(): void
    {
        $this->size = $this->measure() ?? [parent::cols(), parent::lines()];
    }

    /**
     * Get the number of columns.
     *
     * @return int
     */
    public function cols(): int
    {
        if ($this->size === null) {
            $this->initDimensions();
        }

        return $this->size[0];
    }

    /**
     * Get the number of rows.
     *
     * @return int
     */
    public function lines(): int
    {
        if ($this->size === null) {
            $this->initDimensions();
        }

        return $this->size[1];
    }

    /**
     * Get how long a read may wait before the terminal is to be asked for its device attributes, or given up on: a
     * terminal gone is noticed on time.
     *
     * @return float In seconds.
     */
    protected function untilProbe(): float
    {
        if (!$this->answers) {
            return $this->timeout;
        }

        $due = match (true) {
            $this->probed === null || $this->probed < $this->heard => $this->heard + $this->probeAfter,
            $this->wasLastAsk() => $this->probed + $this->answerWithin,
            default => $this->probed + $this->probeAfter,
        };

        return max(0.05, $due - microtime(true));
    }

    /**
     * Ask the terminal for its background colour, waiting for its answer at most the timeout. Call it with the
     * terminal in its raw mode (`setTty`).
     *
     * @param float $timeout
     *
     * @return array{0: int, 1: int, 2: int}|null The colour, or null when the terminal didn't tell it.
     */
    public function background(float $timeout = 0.3): ?array
    {
        return self::colorOf($this->ask("\e]11;?\e\\", $timeout));
    }

    /**
     * Ask the terminal for its device attributes alone, to know if it answers them (`answers`), when its background
     * isn't asked. Call it with the terminal in its raw mode (`setTty`).
     *
     * @param float $timeout
     *
     * @return bool
     */
    public function probe(float $timeout = 0.3): bool
    {
        if (!$this->asked) {
            $this->ask('', $timeout);
        }

        return $this->answers;
    }

    /**
     * Send a query followed by a request for the device attributes, and get what the terminal answered until their
     * answer came, or the timeout passed; the answer tells that the terminal `answers` them.
     *
     * @param string $query
     * @param float $timeout
     *
     * @return string
     */
    protected function ask(string $query, float $timeout): string
    {
        fwrite($this->output, $query . "\e[c");
        fflush($this->output);
        $answer = '';
        $until = microtime(true) + $timeout;

        while (($left = $until - microtime(true)) > 0 && !preg_match(self::ANSWER, $answer)) {
            $read = [$this->input];
            $write = $except = null;

            if (!@stream_select($read, $write, $except, 0, (int) ($left * 1_000_000))) {
                break;
            }

            $answer .= (string) fread($this->input, 1024);
        }

        $this->asked = true;
        $answered = (bool) preg_match(self::ANSWER, $answer);
        $this->answers = $this->answers || $answered;
        // Not answered in time: a late answer may still come, and is taken out of the reads
        $this->awaited = $answered ? null : microtime(true);
        $this->heard = microtime(true);

        return $answer;
    }

    /**
     * Get the colour of a terminal's answer to `OSC 11`, such as `ESC ] 11 ; rgb:1919/1a1a/1c1c ESC \`.
     *
     * @param string $answer
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    public static function colorOf(string $answer): ?array
    {
        if (!preg_match('/\e\]11;rgb:([0-9a-f]+)\/([0-9a-f]+)\/([0-9a-f]+)/i', $answer, $match)) {
            return null;
        }

        return array_map(fn (string $hex) => (int) round(hexdec($hex) / (16 ** strlen($hex) - 1) * 255), array_slice($match, 1, 3));
    }

    /**
     * Measure the terminal with `stty size`, which reads the terminal of stdin.
     *
     * @return array{0: int, 1: int}|null
     */
    protected function measure(): ?array
    {
        try {
            $process = proc_open(['stty', 'size'], [0 => $this->input, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

            if (!is_resource($process)) {
                return null;
            }

            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        } catch (Throwable) {
            return null;
        }

        return preg_match('/^(\d+)\s+(\d+)/', trim($output), $match) && (int) $match[2] > 0
            ? [(int) $match[2], (int) $match[1]]
            : null;
    }
}
