<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Support\Facades\App;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\FormOutput;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\FormSelect;
use PryTax\Console\Terminal\FormText;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Class FormOutputTest.
 *
 * The terminal's forms drawn as its screens are (fix 1a, item 18): without colour, Prompts' colour codes are dropped
 * and bold, dim and reverse kept; with `--ascii`, its box and bullet characters are ASCII of the same width; the
 * cursor's movements and the rest pass as they are; with colour and Unicode, the form is Prompts' own.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class FormOutputTest extends TestCase
{
    /**
     * Test that the colours of 16, 256 and 24 bits are dropped from the escape sequences, and the rest kept.
     *
     * @return void
     */
    public function testDropsTheColoursAndKeepsTheRest(): void
    {
        $this->assertSame("\e[1mbold\e[22m", FormOutput::withoutColors("\e[1mbold\e[22m"));
        $this->assertSame('cyan', FormOutput::withoutColors("\e[36mcyan\e[39m"));
        $this->assertSame("\e[1mgray", FormOutput::withoutColors("\e[90;1mgray"));
        $this->assertSame("\e[7m256\e[0m", FormOutput::withoutColors("\e[38;5;208;7m256\e[0m"));
        $this->assertSame("\e[2mrgb", FormOutput::withoutColors("\e[2;48;2;10;20;30mrgb\e[49m"));
        $this->assertSame("\e[m\e[2A\e[J\e[?25l", FormOutput::withoutColors("\e[m\e[2A\e[J\e[?25l"));
    }

    /**
     * Test that the box and bullet characters are ASCII of the same width, the Cyrillic and the escape sequences kept.
     *
     * @return void
     */
    public function testMakesTheBoxesAscii(): void
    {
        $output = new FormOutput(new BufferedOutput, true, true);

        $this->assertSame("\e[36m+\e[39m Клієнт ---+", $output->filtered("\e[36m┌\e[39m Клієнт ───┐"));
        $this->assertSame('| > * Kestrel  o Nordwave ! ~  ', $output->filtered('│ › ● Kestrel  ○ Nordwave ⚠ …  '));
        $this->assertSame(mb_strwidth('└──┘ ⚠'), mb_strwidth($output->filtered('└──┘ ⚠')));
    }

    /**
     * Test that a long text Prompts cuts in an edit field is marked with `~` in ASCII, never in a `.`, which would read as the
     * end of the text's own sentence.
     *
     * @return void
     */
    public function testMarksATextCutInAFieldWithATilde(): void
    {
        App::setLocale('uk');
        Prompt::fake([Key::ENTER]);
        FormPrompts::run(fn () => (new FormText('Опис', str_repeat('IT services in accordance with the agreement ', 4)))->prompt(), color: false, ascii: true);
        $field = array_find(explode(PHP_EOL, Prompt::strippedContent()), fn (string $line) => str_contains($line, 'IT services'));

        $this->assertNotNull($field);
        // The cursor at its end, the text's start is cut
        $this->assertMatchesRegularExpression('/^ \| ~ordance with the agreement /', $field);
        $this->assertStringNotContainsString('.', $field);
    }

    /**
     * Test that a form asked without colour and in ASCII is drawn so (and still answers), and that with colour and
     * Unicode it is Prompts' own, its output as it was after.
     *
     * @return void
     */
    public function testDrawsTheFormAsTheScreensAre(): void
    {
        App::setLocale('uk');
        Prompt::fake(['5', Key::ENTER]);
        $answer = FormPrompts::run(fn () => (new FormText('Години'))->prompt(), color: false, ascii: true);
        $content = Prompt::content();

        $this->assertSame('5', $answer);
        $this->assertDoesNotMatchRegularExpression('/\e\[[0-9;]*(3\d|9\d)(;[0-9;]*)?m/', $content);
        $this->assertStringNotContainsString('┌', $content);
        $this->assertStringContainsString('+ Години -', $content);
        $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7f\x{0400}-\x{04ff}]/u', $content);

        Prompt::fake([Key::DOWN, Key::ENTER]);
        $chosen = FormPrompts::run(fn () => (new FormSelect('Клієнт', [1 => 'Brightline', 2 => 'Kestrel']))->prompt(), color: true, ascii: false);
        $content = Prompt::content();

        $this->assertSame(2, $chosen);
        $this->assertStringContainsString('┌ Клієнт', Prompt::strippedContent());
        $this->assertMatchesRegularExpression('/\e\[36m/', $content);
    }
}
