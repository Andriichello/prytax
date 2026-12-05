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
 * It also tells when the terminal is gone: its input ended or failed (`gone`), or, for a terminal that answered the
 * device attributes at start, it stopped answering them (`alive()`): a `docker exec` keeps the container's
 * pseudo-terminal open after its client was killed or its window closed, so neither an end of input nor a hangup ever
 * comes there, and only the silence tells.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class AppTerminal extends Terminal
{
    /**
     * How long the terminal may stay silent (no key, no answer) before it is asked for its device attributes, in
     * seconds: an idle app asks about this often.
     *
     * @var float
     */
    public const float PROBE_AFTER = 10.0;

    /**
     * How long an answer to the device attributes is waited for before the terminal counts as gone, in seconds: a
     * slow link or a busy machine answers well within it. It is the last resort for a process left without its
     * window (`./start terminal` stops its own run at once on a signal).
     *
     * @var float
     */
    public const float GIVE_UP_AFTER = 30.0;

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
     * Whether the terminal answered the device attributes (`ESC [ c`) at start, so its silence later means it's gone.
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
     * When the device attributes were last asked while nothing came, or null.
     *
     * @var float|null
     */
    protected ?float $probed = null;

    /**
     * AppTerminal constructor.
     *
     * @param float $timeout How long a read waits for a key, in seconds, before it gives up with an empty string.
     * @param resource $input The terminal's input.
     * @param resource $output The terminal's output, for the queries.
     * @param float $probeAfter How long the terminal may stay silent before it is asked for its device attributes.
     * @param float $giveUpAfter How long an answer is waited for before the terminal counts as gone.
     */
    public function __construct(
        public float $timeout = 0.25,
        protected mixed $input = STDIN,
        protected mixed $output = STDOUT,
        public float $probeAfter = self::PROBE_AFTER,
        public float $giveUpAfter = self::GIVE_UP_AFTER,
    ) {
        parent::__construct();
        $this->heard = microtime(true);
    }

    /**
     * Read what the terminal sent, or an empty string when nothing came in time (or a signal came), or when the
     * input ended or failed: then the terminal is `gone`.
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

        $this->heard = microtime(true);

        return $input;
    }

    /**
     * Tell if the terminal is still there: its input hasn't ended and, when it answered the device attributes at
     * start, it answers them still. Call it between reads: after a silence of `probeAfter` it asks them, and the
     * terminal is gone when nothing came `giveUpAfter` later.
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

        if ($this->probed === null || $this->probed < $this->heard) {
            $this->probed = $now;

            if (@fwrite($this->output, "\e[c") === false || !@fflush($this->output)) {
                $this->gone = true;
            }

            return !$this->gone;
        }

        if ($now - $this->probed >= $this->giveUpAfter) {
            $this->gone = true;
        }

        return !$this->gone;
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

        $due = $this->probed === null || $this->probed < $this->heard
            ? $this->heard + $this->probeAfter
            : $this->probed + $this->giveUpAfter;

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

        while (($left = $until - microtime(true)) > 0 && !preg_match('/\e\[\?[0-9;]*c/', $answer)) {
            $read = [$this->input];
            $write = $except = null;

            if (!@stream_select($read, $write, $except, 0, (int) ($left * 1_000_000))) {
                break;
            }

            $answer .= (string) fread($this->input, 1024);
        }

        $this->asked = true;
        $this->answers = $this->answers || (bool) preg_match('/\e\[\?[0-9;]*c/', $answer);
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
