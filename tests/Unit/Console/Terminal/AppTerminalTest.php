<?php

namespace Tests\Unit\Console\Terminal;

use PHPUnit\Framework\TestCase;
use PryTax\Console\Terminal\AppTerminal;

/**
 * Class AppTerminalTest.
 *
 * The full-screen app's terminal tells when it is gone: its input ended, or, having answered the device attributes at
 * start, it stopped answering them (as under a `docker exec` whose client was killed: the container's
 * pseudo-terminal stays open, and only the silence tells).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Unit\Console\Terminal
 */
class AppTerminalTest extends TestCase
{
    /**
     * The terminal's input: its end, and the person's terminal's.
     *
     * @var array{0: resource, 1: resource}
     */
    protected array $input;

    /**
     * The terminal's output: its end, and the person's terminal's.
     *
     * @var array{0: resource, 1: resource}
     */
    protected array $output;

    /**
     * Set up the pairs of sockets.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->input = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->output = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($this->output[1], false);
    }

    /**
     * Test that the terminal is gone when its input ends, and a read then returns at once.
     *
     * @return void
     */
    public function testIsGoneWhenTheInputEnds(): void
    {
        $terminal = $this->terminal();
        fwrite($this->input[1], 'j');

        $this->assertSame('j', $terminal->read());
        $this->assertTrue($terminal->alive());

        fclose($this->input[1]);

        $this->assertSame('', $terminal->read());
        $this->assertTrue($terminal->gone);
        $this->assertFalse($terminal->alive());
        $this->assertSame('', $terminal->read());
    }

    /**
     * Test that a terminal which answered the device attributes is asked them after a silence, and again while it
     * stays silent, so one lost answer doesn't end it: the answer to a later ask keeps it alive.
     *
     * @return void
     */
    public function testAsksAgainWhileSilentSoALostAnswerDoesNotEndIt(): void
    {
        $terminal = $this->terminal();
        fwrite($this->input[1], "\e[?62;22c");

        $this->assertTrue($terminal->probe());
        $this->assertSame("\e[c", fread($this->output[1], 64));

        // Silent twice as long as before the first ask: asked twice, the first answer lost
        $this->assertSame(2, $this->idle($terminal, 0.13));
        $this->assertTrue($terminal->alive());

        fwrite($this->input[1], "\e[?62;22c");
        $this->assertSame('', $terminal->read());
        $this->assertTrue($terminal->alive());

        // Heard again: the silence counts from the answer
        $this->assertSame(0, $this->idle($terminal, 0.03));
        $this->assertFalse($terminal->gone);
    }

    /**
     * Test that a terminal which stops answering is asked every `probeAfter` and gone only when the ask made after a
     * silence of `giveUpAfter` isn't answered within `answerWithin` either.
     *
     * @return void
     */
    public function testIsGoneWhenItStopsAnswering(): void
    {
        $terminal = $this->terminal();
        fwrite($this->input[1], "\e[?62;22c");
        $this->assertTrue($terminal->probe());
        fread($this->output[1], 64);
        $start = microtime(true);

        $this->assertSame(3, $this->idle($terminal, 1.0));
        $elapsed = microtime(true) - $start;

        $this->assertTrue($terminal->gone);
        $this->assertFalse($terminal->alive());
        $this->assertGreaterThanOrEqual(0.18, $elapsed);
        $this->assertLessThan(0.5, $elapsed);
    }

    /**
     * Test that a terminal whose first answer comes after the start-up wait counts as one that answers: the late
     * answer is taken out of the read, and the terminal is asked again after a silence.
     *
     * @return void
     */
    public function testCountsAnAnswerLaterThanTheStartUpWait(): void
    {
        $terminal = $this->terminal();

        $this->assertFalse($terminal->probe(0.01));
        $this->assertSame("\e[c", fread($this->output[1], 64));

        fwrite($this->input[1], "\e[?62;22c");
        $this->assertSame('', $terminal->read());
        $this->assertTrue($terminal->answers);

        $this->assertSame(1, $this->idle($terminal, 0.08));
        $this->assertTrue($terminal->alive());
    }

    /**
     * Test that by default a terminal which answered is left alone through a short silence: it is asked only after
     * `PROBE_AFTER` without any input, asked again as often while silent, and given up on only `ANSWER_WITHIN` after
     * the ask made after `GIVE_UP_AFTER` of silence.
     *
     * @return void
     */
    public function testWaitsPatientlyByDefault(): void
    {
        $terminal = new AppTerminal(0.05, $this->input[0], $this->output[0]);
        fwrite($this->input[1], "\e[?62;22c");

        $this->assertTrue($terminal->probe());
        $this->assertSame("\e[c", fread($this->output[1], 64));

        $this->assertSame('', $terminal->read());
        $this->assertSame('', $terminal->read());
        $this->assertTrue($terminal->alive());
        $this->assertSame('', (string) fread($this->output[1], 64));
        $this->assertSame(AppTerminal::PROBE_AFTER, $terminal->probeAfter);
        $this->assertSame(AppTerminal::GIVE_UP_AFTER, $terminal->giveUpAfter);
        $this->assertSame(AppTerminal::ANSWER_WITHIN, $terminal->answerWithin);
        $this->assertGreaterThanOrEqual(10.0, AppTerminal::PROBE_AFTER);
        $this->assertGreaterThanOrEqual(30.0, AppTerminal::GIVE_UP_AFTER);
    }

    /**
     * Test that a terminal which didn't answer the device attributes at start is never asked again, nor given up on.
     *
     * @return void
     */
    public function testDoesNotAskATerminalThatNeverAnswered(): void
    {
        $terminal = $this->terminal();

        $this->assertFalse($terminal->probe());
        $this->assertSame("\e[c", fread($this->output[1], 64));

        $this->assertSame('', $terminal->read());
        $this->assertSame('', $terminal->read());

        $this->assertTrue($terminal->alive());
        $this->assertFalse($terminal->probe());
        $this->assertSame('', (string) fread($this->output[1], 64));
    }

    /**
     * Test that a read never gives out an answer to the device attributes, which arrives on the same input as the
     * person's typing: alone, glued to typed keys on either side, or split across two reads (its start held back until
     * its rest comes, and given out as it is when what follows isn't its rest).
     *
     * @return void
     */
    public function testTakesTheAnswersOutOfWhatIsTyped(): void
    {
        $terminal = $this->terminal();
        fwrite($this->input[1], "\e[?62;22c");
        $this->assertTrue($terminal->probe());

        foreach (["\e[?62;22c" => '', "8\e[?62;22c" => '8', "\e[?62;22c6" => '6', "a\e[?1;2cb\e[A" => "ab\e[A", "\e[?62;22c\e" => "\e"] as $sent => $read) {
            fwrite($this->input[1], $sent);
            $this->assertSame($read, $terminal->read(), json_encode($sent));
        }

        foreach ([["5\e[?62;", '5'], ['22c', ''], ["\e[?6", ''], ['2;22c7', '7'], ["\e[?", ''], ['x', "\e[?x"]] as [$sent, $read]) {
            fwrite($this->input[1], $sent);
            $this->assertSame($read, $terminal->read(), json_encode($sent));
        }
    }

    /**
     * Test that an Esc read while an answer is awaited (asked, not answered) is given a moment for the answer's rest,
     * so an answer split right after its Esc is never taken for the Esc key; a lone Esc is still a key, given out at
     * once when nothing is awaited and after the moment when nothing follows.
     *
     * @return void
     */
    public function testNeverTakesAnAnswersEscForTheEscKey(): void
    {
        $terminal = new AppTerminal(0.02, $this->input[0], $this->output[0], 5.0, 15.0, 3.0);
        fwrite($this->input[1], "\e[?62;22c");
        $this->assertTrue($terminal->probe());
        fread($this->output[1], 64);

        // Nothing awaited: the Esc key at once
        fwrite($this->input[1], "\e");
        $start = microtime(true);
        $this->assertSame("\e", $terminal->read());
        $this->assertLessThan(0.2, microtime(true) - $start);

        // Silent past `probeAfter`: asked, so an answer is awaited
        (fn () => $this->heard -= 6.0)->call($terminal);
        $this->assertTrue($terminal->alive());
        $this->assertSame("\e[c", fread($this->output[1], 64));

        // The answer's Esc first, its rest 0.1 s later
        fwrite($this->input[1], "\e");
        $rest = proc_open([PHP_BINARY, '-r', 'usleep(100000); echo "[?62;22c";'], [1 => $this->input[1]], $pipes);
        $this->assertSame('', $terminal->read());
        proc_close($rest);
        $this->assertTrue($terminal->answers);
        (fn () => $this->probed = null)->call($terminal);

        // Asked again, and the Esc key pressed with nothing after it: given out once the moment passed
        (fn () => $this->heard -= 6.0)->call($terminal);
        $this->assertTrue($terminal->alive());
        $this->assertSame("\e[c", fread($this->output[1], 64));
        fwrite($this->input[1], "\e");
        $start = microtime(true);
        $this->assertSame("\e", $terminal->read());
        $this->assertGreaterThanOrEqual(AppTerminal::REST_WITHIN - 0.05, microtime(true) - $start);
    }

    /**
     * Get the terminal on the sockets, with short waits: asked after 0.05 s of silence and every 0.05 s after, for
     * the last time after 0.15 s, and gone 0.03 s later.
     *
     * @return AppTerminal
     */
    protected function terminal(): AppTerminal
    {
        return new AppTerminal(0.02, $this->input[0], $this->output[0], 0.05, 0.15, 0.03);
    }

    /**
     * Let the app idle as its loop does (a read, then whether the terminal is alive) for a while or until the
     * terminal is gone, and count how often the terminal was asked for its device attributes meanwhile.
     *
     * @param AppTerminal $terminal
     * @param float $seconds
     *
     * @return int
     */
    protected function idle(AppTerminal $terminal, float $seconds): int
    {
        $until = microtime(true) + $seconds;

        while (microtime(true) < $until && !$terminal->gone) {
            $this->assertSame('', $terminal->read());
            $terminal->alive();
        }

        return substr_count((string) fread($this->output[1], 1024), "\e[c");
    }
}
