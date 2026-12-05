<?php

namespace PryTax\Console\Terminal;

use RuntimeException;

/**
 * Class TerminalException.
 *
 * Thrown when the terminal can't read as asked: no user or ФОП to read as, one which isn't there or can't sign in,
 * a role which doesn't allow the read, or a period which isn't one. Its message is already translated and says what
 * to do; the commands print it and fail.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class TerminalException extends RuntimeException
{
    //
}
