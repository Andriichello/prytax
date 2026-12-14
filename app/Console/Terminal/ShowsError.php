<?php

namespace PryTax\Console\Terminal;

/**
 * Trait ShowsError.
 *
 * A prompt of a terminal's form, which is asked again after the API refused what was typed (a 422): it is drawn first
 * with the API's message under it, in the colour and place of its own validation's message, until a key is pressed;
 * drawn by its parent's renderer.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
trait ShowsError
{
    /**
     * The message to show under the prompt when it is first drawn, or null.
     *
     * @var string|null
     */
    public ?string $shownError = null;

    /**
     * Draw the prompt with its parent's renderer: called before the parent's constructor, which may already measure a
     * frame (a select's scrolling).
     *
     * @return void
     */
    protected static function useParentRenderer(): void
    {
        static::$themes['default'][static::class] ??= static::$themes['default'][get_parent_class(static::class)];
    }

    /**
     * Render the prompt: at first with the API's message, where there is one.
     *
     * @return void
     */
    protected function render(): void
    {
        if ($this->state !== 'initial' || $this->shownError === null) {
            parent::render();

            return;
        }

        $this->state = 'error';
        $this->error = $this->shownError;
        $this->shownError = null;
        $this->terminal()->initDimensions();
        $this->prevFrame = $this->renderTheme();
        static::output()->write($this->prevFrame);
    }
}
