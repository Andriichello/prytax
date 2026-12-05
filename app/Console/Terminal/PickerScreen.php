<?php

namespace PryTax\Console\Terminal;

/**
 * Class PickerScreen.
 *
 * The body of the ФОП picker, which the app opens on when several ФОП can be read and none is named, and `f` opens:
 * a list of the ФОП, the active first (as `TerminalSession::profiles()` orders them), the closed ones marked, the
 * cursor's on the selection's background with its marker; scrolled to keep the cursor in view.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class PickerScreen
{
    /**
     * PickerScreen constructor.
     *
     * @param list<array{id: int, full_name: string, short_name: string, is_active: bool}> $profiles
     * @param int $cursor
     * @param Style $style
     */
    public function __construct(protected array $profiles, protected int $cursor, protected Style $style) {}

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
        $visible = max(1, $height - 2);
        $offset = max(0, min($this->cursor - intdiv($visible, 2), count($this->profiles) - $visible));
        $lines = [$this->style->bold(trans('terminal.app.picker.title')), ''];

        foreach (array_slice($this->profiles, $offset, $visible, true) as $index => $profile) {
            $isCursor = $index === $this->cursor;
            $line = ($isCursor ? $this->style->accent($this->style->glyphs->cursor) : ' ')
                . ' ' . $this->style->pad("#{$profile['id']}", 4)
                . ' ' . ($profile['is_active'] ? $profile['full_name'] : $this->style->dim($profile['full_name'] . ' (' . trans('terminal.closed') . ')'));

            $line = $this->style->truncate($line, $width);
            $lines[] = $isCursor ? $this->style->selected(Cells::pad($line, $width)) : $line;
        }

        return $lines;
    }
}
