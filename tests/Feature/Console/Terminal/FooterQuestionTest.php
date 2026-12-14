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
 * nothing else taken for one), edited with Backspace and Ctrl+U, refused in place with how to type it, or as after
 * today; yes by Enter or `y` (only `y` where the write can't be taken back), no by Esc, `n` or Ctrl+C; its line drops
 * the keys' words before the question is cut, wraps onto more lines where the app gives them, and never leaves out
 * the keys.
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
     * Test that a date after today is refused in place, saying so, the typing kept; today is taken.
     *
     * @return void
     */
    public function testRefusesADateAfterToday(): void
    {
        App::setLocale('uk');
        $this->travelTo('2026-12-05 10:00:00');
        $question = FooterQuestion::date('Записати сплату: ЄП 2 050.00. Дата сплати:', '2026-12-05', fn () => null);

        $question->handle(Key::CTRL_U);
        array_map($question->handle(...), str_split('06.12.2026'));
        $this->assertNull($question->handle(Key::ENTER));
        $this->assertSame('Дата — не пізніше за сьогодні, 05.12.2026:', $question->error);
        $this->assertSame('06.12.2026', $question->input);
        $this->assertStringContainsString('! Дата — не пізніше за сьогодні, 05.12.2026: 06.12.2026', Cells::strip($question->line(78, Style::plain())));

        $question->handle(Key::BACKSPACE);
        $question->handle(Key::BACKSPACE);
        $question->handle(Key::BACKSPACE);
        $question->handle(Key::BACKSPACE);
        array_map($question->handle(...), str_split('2025'));
        $this->assertSame(['yes', '2025-12-06'], $question->handle(Key::ENTER));
        $this->assertSame(['yes', '2026-12-05'], FooterQuestion::date('Надіслано:', '2026-12-05', fn () => null)->handle(Key::ENTER));
    }

    /**
     * Test that a question of a write that can't be taken back is done only by `y`: Enter says so and asks on, and its
     * line names `y` for the yes.
     *
     * @return void
     */
    public function testTakesOnlyYWhereItCantBeTakenBack(): void
    {
        App::setLocale('uk');
        $this->travelTo('2026-12-05 10:00:00');
        $question = FooterQuestion::date('Декларацію за III кв. 2026 подано? Дата подання:', '2026-12-05', fn () => null, true);

        $this->assertStringContainsString('y так  esc ні', Cells::strip($question->line(100, Style::plain())));
        $this->assertNull($question->handle(Key::ENTER));
        $this->assertSame(trans('terminal.app.ask.press_y'), $question->error);
        $this->assertNull($question->handle("\r"));
        $this->assertSame(['yes', '2026-12-05'], $question->handle('y'));
        $this->assertSame(['no', null], $question->handle(Key::ESCAPE));
    }

    /**
     * Test that the line drops the keys' words where it is short, and puts the keys on a line of their own before it
     * leaves them out.
     *
     * @return void
     */
    public function testDropsTheKeysWordsButNeverTheKeys(): void
    {
        App::setLocale('uk');
        $question = FooterQuestion::confirm('Заморозити чернетку наст. BL-2026-11-30-14?', fn () => null);
        $style = Style::plain();

        $this->assertSame('? Заморозити чернетку наст. BL-2026-11-30-14?  enter так  esc ні', Cells::strip($question->line(78, $style)));
        $this->assertSame('? Заморозити чернетку наст. BL-2026-11-30-14?  enter/esc', Cells::strip($question->line(58, $style)));
        $this->assertSame("? Заморозити чернетку наст. BL-2026-11-30-14?\n  enter так  esc ні", Cells::strip($question->line(46, $style)));
    }

    /**
     * Test that a question wrapped onto lines whose last leaves no room for the keys (a tax line's payment at 80
     * columns, its date after it; a payment's undoing) shows them on a line of their own, and that one wrapped onto
     * every line it may take shows them after its last line, cut short.
     *
     * @return void
     */
    public function testShowsTheKeysOfAWrappedQuestion(): void
    {
        App::setLocale('uk');
        $style = Style::plain();
        $pay = FooterQuestion::date('Записати сплату: ВЗ 1 302.47 з надходження 19.10.2026 · Brightline Labs LLC, з рахунку ПриватБанк ФОП. Дата сплати:', '2026-12-14', fn () => null);
        $undo = FooterQuestion::confirm('Скасувати сплату ВЗ 1 643.79 з надходження 05.10.2026 · Brightline Labs LLC (сплачено 12.10.2026)? Платіж буде видалено.', fn () => null);

        $this->assertSame([
            '? Записати сплату: ВЗ 1 302.47 з надходження 19.10.2026',
            '  · Brightline Labs LLC, з рахунку ПриватБанк ФОП. Дата сплати: 14.12.2026',
            '  enter так  esc ні',
        ], array_map(rtrim(...), explode("\n", Cells::strip($pay->line(78, $style, 17)))));
        $this->assertSame([
            '? Скасувати сплату ВЗ 1 643.79 з надходження 05.10.2026',
            '  · Brightline Labs LLC (сплачено 12.10.2026)? Платіж буде видалено.',
            '  enter так  esc ні',
        ], explode("\n", Cells::strip($undo->line(78, $style, 17))));

        $long = FooterQuestion::confirm(str_repeat('Записати сплату всіх несплачених рядків за IV кв. 2026. ', 6), fn () => null);
        $lines = explode("\n", Cells::strip($long->line(58, $style)));

        $this->assertCount(4, $lines);
        $this->assertStringEndsWith('…  enter/esc', $lines[3]);
        $this->assertLessThanOrEqual(58, Cells::width($lines[3]));
    }
}
