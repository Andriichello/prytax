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
 * the terminal it is given. Prompts' terminal, its cancel handler and its fallback are as before once the form ends,
 * however it ends. Never instantiated: it reaches Prompts' static state.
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
     *
     * @return TResult
     * @throws FormCancelled When it is left by Esc or Ctrl+C, or stopped.
     */
    public static function run(Closure $form, ?Terminal $terminal = null, ?Closure $stops = null): mixed
    {
        $previous = isset(static::$terminal) ? static::$terminal : null;
        $fallback = static::$shouldFallback;
        static::$terminal = new FormTerminal($terminal ?? static::terminal(), $stops);
        static::$cancelUsing = fn () => throw new FormCancelled;
        static::$shouldFallback = false;

        try {
            return $form();
        } finally {
            static::$cancelUsing = null;
            static::$shouldFallback = $fallback;
            static::$terminal = $previous ?? new Terminal;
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
