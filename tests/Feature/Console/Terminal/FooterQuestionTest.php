<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Support\Facades\App;
use Laravel\Prompts\Key;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\FooterQuestion;
use PryTax\Console\Terminal\Style;
use Tests\TestCase;

/**
 * Class FooterQuestionTest.
 *
 * The full-screen app's question on its footer line: a date typed in the ФОП's date format of the language (and
 * nothing else taken for one), edited with Backspace and Ctrl+U, refused in place with how to type it; yes by Enter or
 * `y`, no by Esc, `n` or Ctrl+C; its line drops the keys' words, then the keys, before the question is cut.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class FooterQuestionTest extends TestCase
{
    /**
     * Test that a date is read in the language's date format only, and a day that doesn't exist is no date.
     *
     * @return void
     */
    public function testReadsADateInTheLanguagesFormat(): void
    {
        App::setLocale('uk');
        $this->assertSame('2026-12-01', FooterQuestion::dateOf('01.12.2026'));
        $this->assertSame('2026-12-05', FooterQuestion::dateOf('5.12.2026'));
        $this->assertNull(FooterQuestion::dateOf('2026-12-01'));
        $this->assertNull(FooterQuestion::dateOf('30.02.2026'));
        $this->assertNull(FooterQuestion::dateOf('32.13.2026'));
        $this->assertNull(FooterQuestion::dateOf(''));

        App::setLocale('en');
        $this->assertSame('2026-12-01', FooterQuestion::dateOf('2026-12-01'));
        $this->assertNull(FooterQuestion::dateOf('01.12.2026'));
    }

    /**
     * Test that the date filled in is edited, a wrong one refused in place with the typing kept, and the answers.
     *
     * @return void
     */
    public function testEditsTheDateAndAnswers(): void
    {
        App::setLocale('uk');
        $question = FooterQuestion::date('Надіслано інвойс KS-2026-10-15-7:', '2026-12-05', fn () => null);

        $this->assertSame('05.12.2026', $question->input);
        $this->assertNull($question->handle(Key::BACKSPACE));
        $this->assertNull($question->handle('x'));
        $this->assertSame('05.12.202', $question->input);
        $this->assertNull($question->handle('6'));
        $this->assertSame(['yes', '2026-12-05'], $question->handle('y'));
        $this->assertSame(['yes', '2026-12-05'], $question->handle(Key::ENTER));

        $question->handle(Key::CTRL_U);
        $this->assertSame('', $question->input);
        $this->assertNull($question->handle(Key::ENTER));
        $this->assertSame('Дата — як ДД.ММ.РРРР:', $question->error);
        $this->assertStringContainsString('! Дата — як ДД.ММ.РРРР:', Cells::strip($question->line(58, Style::plain())));

        foreach ([Key::ESCAPE, 'n', Key::CTRL_C] as $key) {
            $this->assertSame(['no', null], FooterQuestion::confirm('Скасувати інвойс KS-2026-10-15-7?', fn () => null)->handle($key));
        }

        $this->assertSame(['yes', null], FooterQuestion::confirm('Скасувати інвойс KS-2026-10-15-7?', fn () => null)->handle(Key::ENTER));
    }

    /**
     * Test that the line drops the keys' words, then the keys, where it is short, before the question is cut.
     *
     * @return void
     */
    public function testDropsTheKeysBeforeTheQuestion(): void
    {
        App::setLocale('uk');
        $question = FooterQuestion::confirm('Заморозити чернетку наст. BL-2026-11-30-14?', fn () => null);
        $style = Style::plain();

        $this->assertSame('? Заморозити чернетку наст. BL-2026-11-30-14?  enter так  esc ні', Cells::strip($question->line(78, $style)));
        $this->assertSame('? Заморозити чернетку наст. BL-2026-11-30-14?  enter/esc', Cells::strip($question->line(58, $style)));
        $this->assertSame('? Заморозити чернетку наст. BL-2026-11-30-14?', Cells::strip($question->line(46, $style)));
    }
}
