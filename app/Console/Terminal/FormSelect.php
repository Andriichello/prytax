<?php

namespace PryTax\Console\Terminal;

use Laravel\Prompts\SelectPrompt;

/**
 * Class FormSelect.
 *
 * A choice of a terminal's form: Prompts' select, with its cancel message in the session's language, and drawn at
 * first with the API's message under it where the API refused what was chosen (`ShowsError`).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class FormSelect extends SelectPrompt
{
    use ShowsError;

    /**
     * FormSelect constructor.
     *
     * @param string $label
     * @param array<int|string, string> $options By value.
     * @param int|string|null $default The value chosen before, highlighted.
     * @param string|null $error The API's message to show under it at first.
     */
    public function __construct(string $label, array $options, int|string|null $default = null, ?string $error = null)
    {
        static::useParentRenderer();
        parent::__construct($label, $options, $default, min(8, max(1, count($options))));

        $this->cancelMessage = trans('terminal.form.cancelled');
        $this->shownError = $error;
    }
}
