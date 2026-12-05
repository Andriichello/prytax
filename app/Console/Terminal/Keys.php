<?php

namespace PryTax\Console\Terminal;

/**
 * Class Keys.
 *
 * The keys in what the terminal sends at once (keys typed or held fast arrive together): each escape sequence (an
 * arrow, Home, PgDn, Shift+↓) as one key, each other character as one; a terminal's answers to a query (`OSC`, the
 * device attributes) are dropped, so a late answer never reaches the app as keys.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Keys
{
    /**
     * Split what was read into keys.
     *
     * @param string $input
     *
     * @return list<string>
     */
    public static function split(string $input): array
    {
        preg_match_all('/\e\][^\a\e]*(?:\a|\e\\\\)?|\e\[[0-9;?<>=]*[ -\/]*[@-~]|\eO[@-~]|\e\e?|./su', $input, $matches);

        return array_values(array_filter($matches[0], fn (string $key) => !preg_match('/^\e\]|^\e\[\?[0-9;]*c$/', $key)));
    }
}
