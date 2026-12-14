<?php

namespace PryTax\Console\Terminal;

use Closure;
use Laravel\Prompts\TextPrompt;

/**
 * Class FormText.
 *
 * A text field of a terminal's form: Prompts' text, with its cancel message in the session's language, and drawn at
 * first with the API's message under it where the API refused what was typed (`ShowsError`).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class FormText extends TextPrompt
{
    use ShowsError;

    /**
     * FormText constructor.
     *
     * @param string $label
     * @param string $default What the field starts with: what was typed before, or a default.
     * @param (Closure(string): ?string)|null $validate
     * @param string|null $error The API's message to show under it at first.
     * @param string $placeholder
     * @param bool $required Whether it may not be left empty.
     */
    public function __construct(string $label, string $default = '', ?Closure $validate = null, ?string $error = null, string $placeholder = '', bool $required = true)
    {
        static::useParentRenderer();
        parent::__construct($label, $placeholder, $default, $required ? trans('terminal.form.required') : false, $validate);

        $this->cancelMessage = trans('terminal.form.cancelled');
        $this->shownError = $error;
    }
}
