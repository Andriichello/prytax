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
     * Test that a terminal which answered the device attributes is asked them after a silence, is alive while it
     * answers, and gone once it stops.
     *
     * @return void
     */
    public function testIsGoneWhenItStopsAnswering(): void
    {
        $terminal = $this->terminal();
        fwrite($this->input[1], "\e[?62;22c");

        $this->assertTrue($terminal->probe());
        $this->assertSame("\e[c", fread($this->output[1], 64));

        // Silent a while: asked, and answering
        $this->assertSame('', $terminal->read());
        $this->assertTrue($terminal->alive());
        $this->assertSame("\e[c", fread($this->output[1], 64));
        fwrite($this->input[1], "\e[?62;22c");
        $this->assertSame("\e[?62;22c", $terminal->read());
        $this->assertTrue($terminal->alive());

        // Asked again, and silent
        $this->assertSame('', $terminal->read());
        $this->assertTrue($terminal->alive());
        $this->assertSame("\e[c", fread($this->output[1], 64));
        $this->assertSame('', $terminal->read());
        $this->assertSame('', $terminal->read());

        $this->assertFalse($terminal->alive());
        $this->assertTrue($terminal->gone);
    }

    /**
     * Test that by default a terminal which answered is left alone through a short silence: it is asked only after
     * `PROBE_AFTER` without any input, and given up on only `GIVE_UP_AFTER` after that.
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
     * Get the terminal on the sockets, with short waits.
     *
     * @return AppTerminal
     */
    protected function terminal(): AppTerminal
    {
        return new AppTerminal(0.05, $this->input[0], $this->output[0], 0.04, 0.08);
    }
}
