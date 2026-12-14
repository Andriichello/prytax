<?php

namespace PryTax\Console\Terminal;

use RuntimeException;

/**
 * Class FormCancelled.
 *
 * A form of the terminal (`FormPrompts::run()`) left before it was finished: by Esc or Ctrl+C, by its terminal gone,
 * or by the app ending meanwhile (a signal). Nothing of the form is written.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class FormCancelled extends RuntimeException
{
    //
}
