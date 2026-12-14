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
        $this->assertSame("\e[?62;22c", $terminal->read());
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
     * answer is read (for the app to drop), and the terminal is asked again after a silence.
     *
     * @return void
     */
    public function testCountsAnAnswerLaterThanTheStartUpWait(): void
    {
        $terminal = $this->terminal();

        $this->assertFalse($terminal->probe(0.01));
        $this->assertSame("\e[c", fread($this->output[1], 64));

        fwrite($this->input[1], "\e[?62;22c");
        $this->assertSame("\e[?62;22c", $terminal->read());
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
     * Test that while the app is in a form (`pause()`) the silence isn't watched: nothing is asked and the terminal
     * isn't given up on, however long the form takes; on the way back (`resume()`) the silence counts from then, so the
     * time spent in the form doesn't make it look gone, nor asked at once.
     *
     * @return void
     */
    public function testDoesNotWatchTheSilenceDuringAForm(): void
    {
        $terminal = $this->terminal();
        fwrite($this->input[1], "\e[?62;22c");
        $this->assertTrue($terminal->probe());
        fread($this->output[1], 64);

        $terminal->pause();
        $start = microtime(true);

        // Longer than the last ask and its wait: a read waits its whole timeout, and nothing is asked
        $this->assertSame(0, $this->idle($terminal, 0.25));
        $this->assertFalse($terminal->gone);
        $this->assertTrue($terminal->alive());
        $this->assertLessThan(0.4, microtime(true) - $start);

        $terminal->resume();

        $this->assertSame(0, $this->idle($terminal, 0.03));
        $this->assertTrue($terminal->alive());
        $this->assertFalse($terminal->gone);

        // Watched again: silent past `probeAfter` since the return, it is asked
        $this->assertGreaterThanOrEqual(1, $this->idle($terminal, 0.08));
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
