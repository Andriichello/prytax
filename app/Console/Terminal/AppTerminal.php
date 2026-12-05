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
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class AppTerminal extends Terminal
{
    /**
     * The measured columns and rows, or null before measuring.
     *
     * @var array{0: int, 1: int}|null
     */
    protected ?array $size = null;

    /**
     * AppTerminal constructor.
     *
     * @param float $timeout How long a read waits for a key, in seconds, before it gives up with an empty string.
     */
    public function __construct(public float $timeout = 0.25)
    {
        parent::__construct();
    }

    /**
     * Read what the terminal sent, or an empty string when nothing came in time (or a signal came).
     *
     * @return string
     */
    public function read(): string
    {
        $read = [STDIN];
        $write = $except = null;
        $seconds = (int) floor($this->timeout);
        $ready = @stream_select($read, $write, $except, $seconds, (int) (($this->timeout - $seconds) * 1_000_000));

        if (!$ready) {
            return '';
        }

        $input = fread(STDIN, 1024);

        return $input === false ? '' : $input;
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
     * Ask the terminal for its background colour, waiting for its answer at most the timeout. Call it with the
     * terminal in its raw mode (`setTty`).
     *
     * @param float $timeout
     *
     * @return array{0: int, 1: int, 2: int}|null The colour, or null when the terminal didn't tell it.
     */
    public function background(float $timeout = 0.3): ?array
    {
        fwrite(STDOUT, "\e]11;?\e\\\e[c");
        fflush(STDOUT);
        $answer = '';
        $until = microtime(true) + $timeout;

        while (($left = $until - microtime(true)) > 0 && !preg_match('/\e\[\?[0-9;]*c/', $answer)) {
            $read = [STDIN];
            $write = $except = null;

            if (!@stream_select($read, $write, $except, 0, (int) ($left * 1_000_000))) {
                break;
            }

            $answer .= (string) fread(STDIN, 1024);
        }

        return self::colorOf($answer);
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
            $process = proc_open(['stty', 'size'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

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
