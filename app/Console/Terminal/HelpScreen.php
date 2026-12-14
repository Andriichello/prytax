<?php

namespace PryTax\Console\Terminal;

/**
 * Class HelpScreen.
 *
 * The body of the help (`?`): the keys of the overview, of a quarter (its tax lines' cursor, a line paid, every
 * unpaid line paid, a payment undone, the declaration filed), of the list of invoices (a new one too), each
 * with `+` for a receipt without an invoice, of an invoice (its writes too, a receipt of it), of the footer's
 * question, of the ФОП picker (when there are several ФОП) and of every screen, each with what it does, as
 * `TerminalApp` handles them, and, while the integration allows no changes, that they are off and where an owner
 * allows them; scrolled where it is taller than the body.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class HelpScreen
{
    /**
     * The first line shown, after the body is drawn (kept in range).
     *
     * @var int
     */
    public int $offset;

    /**
     * Whether the help is taller than the body, so it scrolls, after the body is drawn.
     *
     * @var bool
     */
    public bool $scrolls = false;

    /**
     * HelpScreen constructor.
     *
     * @param Style $style
     * @param bool $hasProfiles Whether several ФОП can be read, so `f` and the picker choose another.
     * @param int $offset The first line shown before.
     * @param bool $writes Whether the integration allows changes.
     */
    public function __construct(protected Style $style, protected bool $hasProfiles = true, int $offset = 0, protected bool $writes = true)
    {
        $this->offset = $offset;
    }

    /**
     * Get the keys of each part, and what they do.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public function sections(): array
    {
        $glyphs = $this->style->glyphs;
        $arrows = $glyphs->ascii ? 'up/down' : "$glyphs->up/$glyphs->down";
        $help = fn (string $name) => trans("terminal.app.help.$name");

        return array_filter([
            'overview' => array_values(array_filter([
                ["$arrows  k/j  PgUp/PgDn", $help('move')],
                ['Home/End  g/G', $help('ends')],
                ["J/K  Shift+$arrows", $help('range')],
                ['Esc', $help('drop')],
                ["Enter  $glyphs->right  l", $help('open')],
                ['c', $help('chart')],
                ['+', $help('receipt_without')],
                $this->hasProfiles ? ['f', $help('profile')] : null,
            ])),
            'quarter' => [
                ["$arrows  k/j  PgUp/PgDn  Space", $help('scroll')],
                ['Home/End  g/G', $help('receipts_ends')],
                ["Esc  $glyphs->left  h  Backspace", $help('back')],
                ['Tab  Shift+Tab', $help('tax_line')],
                ['p', $help('pay')],
                ['P', $help('pay_all')],
                ['u', $help('undo')],
                ['D', $help('file')],
                ['+', $help('receipt_without')],
            ],
            'invoices' => [
                ["$arrows  k/j  PgUp/PgDn", $help('invoice_move')],
                ['Home/End  g/G', $help('invoice_ends')],
                ['Tab  Shift+Tab', $help('filter')],
                ["Enter  $glyphs->right  l", $help('invoice_open')],
                ['n', $help('new')],
                ['+', $help('receipt_without')],
            ],
            'invoice' => [
                ["$arrows  k/j  PgUp/PgDn  Space", $help('invoice_scroll')],
                ['Home/End  g/G', $help('invoice_scroll_ends')],
                ["Esc  $glyphs->left  h", $help('invoice_back')],
                ['z', $help('freeze')],
                ['Z', $help('unfreeze')],
                ['s', $help('send')],
                ['p', $help('receipt')],
                ['x', $help('cancel')],
                ['Backspace  Delete', $help('delete')],
                ['d', $help('pdf')],
            ],
            'question' => [
                ['Enter  y', $help('answer_yes')],
                ['Esc  n', $help('answer_no')],
            ],
            'picker' => $this->hasProfiles ? [
                ["$arrows  k/j  Home/End", $help('pick')],
                ["Enter  $glyphs->right  l", $help('pick_open')],
                ["Esc  $glyphs->left  h", $help('pick_back')],
            ] : [],
            'everywhere' => [
                ['1  2', $help('tabs')],
                ['r', $help('reload')],
                ['?', $help('help')],
                ['q  Ctrl+C  Ctrl+D', $help('quit')],
            ],
        ]);
    }

    /**
     * Get the lines of the body: each key's description wrapped under its own column where the width is short; from
     * the offset (kept in range) where the help is taller than the body.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    public function lines(int $width, int $height): array
    {
        $sections = $this->sections();
        $keyWidth = max(array_map(fn (array $key) => Cells::width($key[0]), array_merge(...array_values($sections))));
        $lines = [$this->style->bold(trans('terminal.app.help.title'))];

        if (!$this->writes) {
            array_push($lines, ...$this->style->flow([[trans('terminal.app.help.writes_off'), 'warning']], $width, 0));
        }

        foreach ($sections as $name => $keys) {
            $lines[] = '';
            $lines[] = $this->style->dim(trans("terminal.app.help.$name"));

            foreach ($keys as [$key, $does]) {
                foreach ($this->style->flow([[$does]], max(1, $width - $keyWidth - 4), 0) as $index => $part) {
                    $lines[] = '  ' . ($index === 0 ? $this->style->bold($this->style->pad($key, $keyWidth)) : str_repeat(' ', $keyWidth)) . '  ' . $part;
                }
            }
        }

        $this->scrolls = count($lines) > $height;
        $this->offset = max(0, min($this->offset, count($lines) - $height));

        return array_map(fn (string $line) => $this->style->truncate($line, $width), array_slice($lines, $this->offset, max(0, $height)));
    }
}
