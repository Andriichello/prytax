<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Filesystem\Filesystem;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalFiles;
use Tests\TestCase;

/**
 * Class TerminalFilesTest.
 *
 * Where a file the terminal saves for the person lands (R5), in a temporary folder: a name that never leaves its
 * folder; never over a file (`name (2).pdf`); the launcher's outbox of the run, the old ones removed when one is made;
 * the folder the command runs in, else `storage/app/terminal/saved/`; `--output`'s folder or new file; the state kept
 * for `--resume` taken back once, a broken one ignored; the names the launcher saved.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalFilesTest extends TestCase
{
    /**
     * The temporary folder, with `here/` (the folder the command runs in) and `storage/` (the terminal's own).
     *
     * @var string
     */
    private string $folder;

    /**
     * Set up the test: the temporary folder.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir() . '/prytax-terminal-files-' . bin2hex(random_bytes(6));
        mkdir("$this->folder/here", 0777, true);
        mkdir("$this->folder/storage", 0777, true);
    }

    /**
     * Tear down the test: the temporary folder removed.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        @chmod("$this->folder/here", 0777);
        (new Filesystem)->deleteDirectory($this->folder);

        parent::tearDown();
    }

    /**
     * Test that a name keeps spaces, Cyrillic, apostrophes and parentheses, but never a folder, a control character,
     * a hidden or empty name, nor more than 255 bytes; and that a taken name is numbered before its extension.
     *
     * @return void
     */
    public function testCleansAndNumbersNames(): void
    {
        $this->assertSame("Рахунок №7 (O'Brien) 2026.pdf", TerminalFiles::nameOf("Рахунок №7 (O'Brien) 2026.pdf"));
        $this->assertSame('_.._etc_passwd', TerminalFiles::nameOf('../../etc/passwd'));
        $this->assertSame('a_b_c.pdf', TerminalFiles::nameOf("a\\b\nc.pdf"));
        $this->assertSame('pdf', TerminalFiles::nameOf('.pdf'));
        $this->assertSame('BL-7.pdf', TerminalFiles::nameOf('..', 'BL-7.pdf'));
        $this->assertSame('invoice.pdf', TerminalFiles::nameOf('', '/'));
        $long = TerminalFiles::nameOf(str_repeat('Ж', 200) . '.pdf');
        $this->assertLessThanOrEqual(255, strlen($long));
        $this->assertStringEndsWith('Ж.pdf', $long);
        $this->assertTrue(mb_check_encoding($long, 'UTF-8'));

        $this->assertSame('Invoice 7.pdf', TerminalFiles::numbered('Invoice 7.pdf', 1));
        $this->assertSame('Invoice 7 (2).pdf', TerminalFiles::numbered('Invoice 7.pdf', 2));
        $this->assertSame('README (3)', TerminalFiles::numbered('README', 3));
    }

    /**
     * Test that, run any other way than by the launcher, the file goes into the folder the command runs in, never over
     * a file there; and into `storage/app/terminal/saved/` when that folder can't be written.
     *
     * @return void
     */
    public function testSavesIntoTheFolderItRunsInNeverOverAFile(): void
    {
        file_put_contents("$this->folder/here/Invoice 7.pdf", 'mine');
        $files = $this->files([]);

        $first = $files->save('Invoice 7.pdf', '%PDF-1');
        $second = $files->save('Invoice 7.pdf', '%PDF-2');

        $this->assertSame(["$this->folder/here/Invoice 7 (2).pdf", "$this->folder/here/Invoice 7 (3).pdf"], [$first, $second]);
        $this->assertSame(['mine', '%PDF-1', '%PDF-2'], [file_get_contents("$this->folder/here/Invoice 7.pdf"), file_get_contents($first), file_get_contents($second)]);
        $this->assertFalse($files->handsOver());

        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestIncomplete('Root writes into any folder: the fallback is not checked.');
        }

        $this->assertNull($files->fellBack);
        chmod("$this->folder/here", 0555);
        $this->assertSame("$this->folder/storage/saved/Invoice 7.pdf", $files->save('Invoice 7.pdf', '%PDF-3'));
        // Saved elsewhere because the folder can't be written: which folder, so that the message says why
        $this->assertSame("$this->folder/here", $files->fellBack);
    }

    /**
     * Test that `--output` writes into a folder it names, or a new file, and refuses a file that exists.
     *
     * @return void
     */
    public function testSavesWhereTheOutputSays(): void
    {
        $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => 'run-1']);
        mkdir("$this->folder/here/out");

        $this->assertSame("$this->folder/here/out/Invoice 7.pdf", $files->save('Invoice 7.pdf', '%PDF', 'out'));
        $this->assertSame("$this->folder/here/mine.pdf", $files->save('Invoice 7.pdf', '%PDF', 'mine.pdf'));
        $this->expectException(TerminalException::class);
        $this->expectExceptionMessage(trans('terminal.pdf.exists', ['path' => "$this->folder/here/mine.pdf"]));

        $files->save('Invoice 7.pdf', '%PDF', "$this->folder/here/mine.pdf");
    }

    /**
     * Test that, run by the launcher, the file goes into the run's outbox, never over a file there, and that making it
     * removes the outboxes and states older than a day, but no younger ones.
     *
     * @return void
     */
    public function testSavesIntoTheRunsOutboxAndRemovesOldOnes(): void
    {
        $outboxes = "$this->folder/storage/outbox";
        mkdir("$outboxes/dead-run", 0777, true);
        file_put_contents("$outboxes/dead-run/Invoice 1.pdf", '%PDF');
        file_put_contents("$outboxes/dead-run.resume.json", '{}');
        mkdir("$outboxes/other-run");
        $old = time() - TerminalFiles::KEPT_FOR - 60;
        touch("$outboxes/dead-run", $old);
        touch("$outboxes/dead-run.resume.json", $old);
        $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => '1764940000-4242-17']);

        $first = $files->save('Invoice 7.pdf', '%PDF-1');
        $second = $files->save('Invoice 7.pdf', '%PDF-2');

        $this->assertTrue($files->handsOver());
        $this->assertSame(["$outboxes/1764940000-4242-17/Invoice 7.pdf", "$outboxes/1764940000-4242-17/Invoice 7 (2).pdf"], [$first, $second]);
        $this->assertSame('644', substr(sprintf('%o', fileperms($first)), -3));
        $this->assertDirectoryDoesNotExist("$outboxes/dead-run");
        $this->assertFileDoesNotExist("$outboxes/dead-run.resume.json");
        $this->assertDirectoryExists("$outboxes/other-run");
    }

    /**
     * Test that a run's id, which isn't one, is no handover: the file then lands as it would without the launcher.
     *
     * @return void
     */
    public function testTakesNoRunIdWhichIsntOne(): void
    {
        foreach (['../up', 'a/b', '', '.hidden', 'a..b'] as $run) {
            $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => $run]);

            $this->assertNull($files->run(), $run);
            $this->assertFalse($files->handsOver(), $run);
        }

        $this->assertFalse($this->files(['PRYTAX_TERMINAL_RUN' => 'run-1'])->handsOver());
    }

    /**
     * Test that the state kept for `--resume` is taken back once (deleted), that a broken one or none starts as usual,
     * and that the names the launcher saved are read one a line.
     *
     * @return void
     */
    public function testKeepsAndTakesBackTheResumeState(): void
    {
        $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => 'run-1', 'PRYTAX_TERMINAL_SAVED' => "./Invoice 7.pdf\n./Рахунок (2).pdf\n"]);

        $files->keepResume(['screen' => 'invoice', 'invoice' => 97]);

        $this->assertFileExists("$this->folder/storage/outbox/run-1.resume.json");
        $this->assertSame(['screen' => 'invoice', 'invoice' => 97], $files->takeResume());
        $this->assertNull($files->takeResume());
        $this->assertSame(['./Invoice 7.pdf', './Рахунок (2).pdf'], $files->saved());

        file_put_contents("$this->folder/storage/outbox/run-1.resume.json", '{broken');
        $this->assertNull($files->takeResume());
        $this->assertFileDoesNotExist("$this->folder/storage/outbox/run-1.resume.json");
        $this->assertNull($this->files([])->takeResume());
        $this->assertSame([], $this->files([])->saved());
    }

    /**
     * Get the files of a run in the environment, in `here/`, with `storage/` as the terminal's folder.
     *
     * @param array<string, string> $env
     *
     * @return TerminalFiles
     */
    private function files(array $env): TerminalFiles
    {
        return new TerminalFiles($env, "$this->folder/here", "$this->folder/storage");
    }
}
