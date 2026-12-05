<?php

namespace PryTax\Console\Terminal;

/**
 * Class SessionEnded.
 *
 * Thrown when the terminal may not go on (builds.md §8): its integration, read afresh on a reload or before a write,
 * is turned off, acts as another user now, or its user can't sign in any more. The full-screen app leaves with its
 * message, which a command prints on stderr with a failure.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class SessionEnded extends TerminalException
{
    //
}
