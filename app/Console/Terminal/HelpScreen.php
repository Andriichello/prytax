<?php

namespace PryTax\Console\Terminal;

/**
 * Class HelpScreen.
 *
 * The body of the help (`?`): the keys of the overview, of a quarter and of every screen, each with what it does.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class HelpScreen
{
    /**
     * HelpScreen constructor.
     *
     * @param Style $style
     * @param bool $hasProfiles Whether several ФОП can be read, so `f` chooses another.
     */
    public function __construct(protected Style $style, protected bool $hasProfiles = true) {}

    /**
     * Get the keys of each part, and what they do.
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public function sections(): array
    {
        $glyphs = $this->style->glyphs;
        $arrows = $glyphs->ascii ? 'up/down' : "$glyphs->up/$glyphs->down";

        return [
            'overview' => array_values(array_filter([
                ["$arrows  k/j", trans('terminal.app.help.move')],
                ['Home/End', trans('terminal.app.help.ends')],
                ['J/K  Shift+' . $arrows, trans('terminal.app.help.range')],
                ['Esc', trans('terminal.app.help.drop')],
                ['Enter  ' . $glyphs->right, trans('terminal.app.help.open')],
                ['c', trans('terminal.app.help.chart')],
                $this->hasProfiles ? ['f', trans('terminal.app.help.profile')] : null,
            ])),
            'quarter' => [
                ["$arrows  PgUp/PgDn", trans('terminal.app.help.scroll')],
                ['Esc  ' . $glyphs->left, trans('terminal.app.help.back')],
            ],
            'everywhere' => [
                ['r', trans('terminal.app.help.reload')],
                ['?', trans('terminal.app.help.help')],
                ['q  Ctrl+C', trans('terminal.app.help.quit')],
            ],
        ];
    }

    /**
     * Get the lines of the body.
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

        foreach ($sections as $name => $keys) {
            $lines[] = '';
            $lines[] = $this->style->dim(trans("terminal.app.help.$name"));

            foreach ($keys as [$key, $does]) {
                $lines[] = '  ' . $this->style->bold($this->style->pad($key, $keyWidth)) . '  ' . $does;
            }
        }

        return array_map(fn (string $line) => $this->style->truncate($line, $width), array_slice($lines, 0, $height));
    }
}
