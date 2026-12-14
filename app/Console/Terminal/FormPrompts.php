<?php

namespace PryTax\Console\Terminal;

use Closure;
use Laravel\Prompts\Prompt;
use Laravel\Prompts\Terminal;

/**
 * Class FormPrompts.
 *
 * How the terminal asks a form of several fields with Laravel Prompts (R4): on the terminal it is given (the app's,
 * which it has left its full screen for), read through a `FormTerminal` (Esc cancels; a terminal gone, or the app
 * ending, stops it), with Ctrl+C cancelling the form (`FormCancelled`) instead of ending the process, which is Prompts'
 * own default, and never Prompts' fallback to plain questions (which Laravel turns on in unit tests): the form reads
 * the terminal it is given. A plain command's form on a real terminal (none given, Prompts' own, stdin and stdout a
 * tty) reads through an `AppTerminal` that watches it as the full-screen app's screens are (`AppTerminal::watching()`):
 * left behind by a `docker exec` whose client was killed, the form is cancelled, nothing written, instead of waiting
 * for ever. It is drawn as the terminal's screens are: without colour where they have none
 * (`NO_COLOR`, a `TERM` without colour, output not decorated), in ASCII with `--ascii` (`PRYTAX_TERMINAL_ASCII`),
 * through `FormOutput`; with colour and Unicode exactly as Prompts draws it. Prompts' terminal, output, cancel handler
 * and fallback are as before once the form ends, however it ends. Never instantiated: it reaches Prompts' static
 * state.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
abstract class FormPrompts extends Prompt
{
    /**
     * Ask the form, and get what it gives.
     *
     * @template TResult
     *
     * @param Closure(): TResult $form The prompts, in order.
     * @param Terminal|null $terminal The terminal to ask on; Prompts' own by default.
     * @param (Closure(): bool)|null $stops Whether the form is to stop now, such as the app ending on a signal.
     * @param bool|null $color Whether it is drawn in colour; as the environment and the output say by default.
     * @param bool|null $ascii Whether it is drawn in ASCII; as `PRYTAX_TERMINAL_ASCII` says by default.
     *
     * @return TResult
     * @throws FormCancelled When it is left by Esc or Ctrl+C, or stopped.
     */
    public static function run(Closure $form, ?Terminal $terminal = null, ?Closure $stops = null, ?bool $color = null, ?bool $ascii = null): mixed
    {
        $previous = isset(static::$terminal) ? static::$terminal : null;
        $output = static::output();
        $fallback = static::$shouldFallback;
        $color ??= Theme::depthFor(getenv(), $output->isDecorated()) !== Theme::NoColor;
        $ascii ??= Glyphs::asciiFor(false, getenv());
        $watching = $terminal === null && get_class(static::terminal()) === Terminal::class && stream_isatty(STDIN) && stream_isatty(STDOUT)
            ? AppTerminal::watching()
            : null;
        static::$terminal = new FormTerminal($watching ?? $terminal ?? static::terminal(), $stops);
        static::$cancelUsing = fn () => throw new FormCancelled;
        static::$shouldFallback = false;

        if (!$color || $ascii) {
            static::setOutput(new FormOutput($output, $color, $ascii));
        }

        try {
            return $form();
        } finally {
            if ($watching !== null) {
                // A prompt cancelled by an exception may still be held: its destructor restores the tty, so it goes first
                gc_collect_cycles();
                $watching->restoreTty();
            }

            static::$cancelUsing = null;
            static::$shouldFallback = $fallback;
            static::$terminal = $previous ?? new Terminal;
            static::setOutput($output);
        }
    }

    /**
     * Get the columns of the terminal the form is asked on.
     *
     * @return int
     */
    public static function cols(): int
    {
        return max(20, static::terminal()->cols());
    }
}
