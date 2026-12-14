<?php

namespace PryTax\Console\Terminal;

use Closure;
use Laravel\Prompts\Key;
use Laravel\Prompts\Terminal;

/**
 * Class FormTerminal.
 *
 * The prompts' terminal while a form of the terminal is asked (`FormPrompts::run()`): the terminal it was given (the
 * app's `AppTerminal`, Prompts' own, or `Prompt::fake()`'s in tests), with Esc reaching a prompt as Ctrl+C (which
 * cancels the form, as the starter's `EscapeTerminal` does), a terminal's answers to a query (the device attributes,
 * `OSC`) dropped, so a late one never reaches a prompt as typed text, and the form cancelled (`FormCancelled`) when
 * the terminal is gone or the app is ending (a signal): a prompt would otherwise wait for ever. On an `AppTerminal`
 * (the full-screen app's, or the one a plain command's form watches its terminal with) the terminal is watched as on
 * a screen (`AppTerminal::alive()` after each read: one that answered the device attributes and stops answering is
 * gone, within the same time), and the tty's signal keys and echo stay off between the prompts too (`-isig -echo`
 * after each prompt restores the mode), so the Ctrl+C key reaches the next prompt as a key, which cancels the form,
 * and is never taken for a SIGINT signal, which ends the app, and an answer arriving between two prompts is never
 * shown.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class FormTerminal extends Terminal
{
    /**
     * FormTerminal constructor.
     *
     * @param Terminal $inner The terminal read from and written to.
     * @param (Closure(): bool)|null $stops Whether the form is to stop now, such as the app ending on a signal.
     */
    public function __construct(public readonly Terminal $inner, protected ?Closure $stops = null)
    {
        parent::__construct();
    }

    /**
     * Read a key: Esc as Ctrl+C, without a terminal's answers.
     *
     * @return string
     * @throws FormCancelled When the terminal is gone, or the form is to stop.
     */
    public function read(): string
    {
        $input = $this->inner->read();
        $gone = $this->inner instanceof AppTerminal
            ? !$this->inner->alive()
            : $input === '' && defined('STDIN') && is_resource(STDIN) && feof(STDIN);

        if ($gone || ($this->stops !== null && ($this->stops)())) {
            throw new FormCancelled;
        }

        $input = (string) preg_replace('/\e\][^\a\e]*(?:\a|\e\\\\)?|\e\[\?[0-9;]*c/', '', $input);

        return $input === Key::ESCAPE ? Key::CTRL_C : $input;
    }

    /**
     * Set the TTY mode.
     *
     * @param string $mode
     *
     * @return void
     */
    public function setTty(string $mode): void
    {
        $this->inner->setTty($mode);
    }

    /**
     * Restore the TTY mode before the prompt: on an `AppTerminal`, without its signal keys and its echo, as the form
     * keeps it between its prompts.
     *
     * @return void
     */
    public function restoreTty(): void
    {
        $this->inner->restoreTty();

        if ($this->inner instanceof AppTerminal) {
            $this->inner->setTty('-isig -echo');
        }
    }

    /**
     * Get the number of columns.
     *
     * @return int
     */
    public function cols(): int
    {
        return $this->inner->cols();
    }

    /**
     * Get the number of rows.
     *
     * @return int
     */
    public function lines(): int
    {
        return $this->inner->lines();
    }

    /**
     * Measure the terminal anew (the app's measures it with `stty size`, so a resize during the form is drawn at).
     *
     * @return void
     */
    public function initDimensions(): void
    {
        $this->inner->initDimensions();
    }

    /**
     * Whether the terminal supports true colour.
     *
     * @return bool
     */
    public function supportsTrueColor(): bool
    {
        return $this->inner->supportsTrueColor();
    }

    /**
     * Leave the form, rather than the process, where a prompt would end it.
     *
     * @return void
     * @throws FormCancelled
     */
    public function exit(): void
    {
        throw new FormCancelled;
    }
}
