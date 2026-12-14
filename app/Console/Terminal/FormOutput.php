<?php

namespace PryTax\Console\Terminal;

use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class FormOutput.
 *
 * The output a terminal's form (`FormPrompts::run()`) is written through when the terminal's screens draw without
 * colour or in ASCII, around the output Prompts writes to: without colour, the colour codes of its escape sequences
 * (the foreground's and background's, of 16, 256 or 24-bit colours) are dropped, while bold, dim, italic, underline and
 * reverse stay; in ASCII, Prompts' box and bullet characters (`┌ │ └ ─ ● ○ › ⚠`) are replaced one for one by ASCII
 * of the same width, the `…` Prompts cuts a long text with by `~` (a `.` would read as the end of the text's own
 * sentence), and the rest of the text as the screens' frames are (`Glyphs::asciiOf`: Cyrillic stays). The
 * cursor's movements, clearing and everything else pass as they are, so Prompts' layout and redrawing don't change.
 * With colour and Unicode it isn't used at all.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class FormOutput extends Output
{
    /**
     * Prompts' box and bullet characters, and their ASCII of the same width.
     *
     * @var array<string, string>
     */
    public const array ASCII = [
        '─' => '-', '│' => '|', '┃' => '|', '┌' => '+', '┐' => '+', '└' => '+', '┘' => '+', '├' => '+', '┤' => '+',
        '┬' => '+', '┴' => '+', '┼' => '+', '›' => '>', '●' => '*', '○' => 'o', '◼' => '#', '◻' => '.', '⚠' => '!',
        '✔' => 'v', '✘' => 'x', '▲' => '^', '▼' => 'v', '⌄' => 'v', '█' => '#', '•' => '*', '…' => '~',
    ];

    /**
     * FormOutput constructor.
     *
     * @param OutputInterface $inner The output Prompts wrote to before.
     * @param bool $color Whether colours are kept.
     * @param bool $ascii Whether the text is made ASCII (and Cyrillic).
     */
    public function __construct(public readonly OutputInterface $inner, protected bool $color, protected bool $ascii)
    {
        parent::__construct($inner->getVerbosity(), $inner->isDecorated(), $inner->getFormatter());
    }

    /**
     * Get how many new lines were written last, as the output written through counts them (Prompts asks it).
     *
     * @return int
     */
    public function newLinesWritten(): int
    {
        return method_exists($this->inner, 'newLinesWritten') ? (int) $this->inner->newLinesWritten() : 1;
    }

    /**
     * Write as it is, bypassing the count of new lines, as Prompts' own output does.
     *
     * @param string $message
     *
     * @return void
     */
    public function writeDirectly(string $message): void
    {
        $message = $this->filtered($message);

        match (true) {
            method_exists($this->inner, 'writeDirectly') => $this->inner->writeDirectly($message),
            method_exists($this->inner, 'getOutput') => $this->inner->getOutput()->write($message, false, self::OUTPUT_RAW),
            default => $this->inner->write($message, false, self::OUTPUT_RAW),
        };
    }

    /**
     * Write the message, formatted already, through the inner output as it is.
     *
     * @param string $message
     * @param bool $newline
     *
     * @return void
     */
    protected function doWrite(string $message, bool $newline): void
    {
        $this->inner->write($this->filtered($message), $newline, self::OUTPUT_RAW);
    }

    /**
     * Get the text without its colours (unless they are kept), and in ASCII (when asked).
     *
     * @param string $text
     *
     * @return string
     */
    public function filtered(string $text): string
    {
        if (!$this->color) {
            $text = self::withoutColors($text);
        }

        return $this->ascii ? Glyphs::asciiOf(strtr($text, self::ASCII)) : $text;
    }

    /**
     * Get the text with the colour codes of its escape sequences (SGR) dropped: 30–39, 40–49, 90–97, 100–107, and
     * 38/48 with their 256 or 24-bit colour; a sequence of colours alone is dropped whole, the rest keep their other
     * codes (bold, dim, italic, underline, reverse, their resets, and the reset of all).
     *
     * @param string $text
     *
     * @return string
     */
    public static function withoutColors(string $text): string
    {
        return (string) preg_replace_callback('/\e\[([0-9;:]*)m/', function (array $match): string {
            if ($match[1] === '') {
                return $match[0];
            }

            $codes = explode(';', $match[1]);
            $kept = [];

            for ($index = 0; $index < count($codes); $index++) {
                $code = (int) explode(':', $codes[$index])[0];

                if (in_array($code, [38, 48, 58], true) && !str_contains($codes[$index], ':')) {
                    // Its colour follows: 5;n or 2;r;g;b
                    $index += ($codes[$index + 1] ?? '') === '5' ? 2 : ((($codes[$index + 1] ?? '') === '2') ? 4 : 0);

                    continue;
                }

                if (($code >= 30 && $code <= 39) || ($code >= 40 && $code <= 49) || ($code >= 90 && $code <= 97) || ($code >= 100 && $code <= 107) || in_array($code, [38, 48, 58, 59], true)) {
                    continue;
                }

                $kept[] = $codes[$index];
            }

            return $kept === [] ? '' : "\e[" . implode(';', $kept) . 'm';
        }, $text);
    }
}
