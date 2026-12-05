<?php

namespace PryTax\Console\Terminal;

/**
 * Interface TerminalSource.
 *
 * What the full-screen app reads: the ФОП it may show, a ФОП's overview (`OverviewData`) and one quarter
 * (`QuarterData`), as plain arrays. `SessionSource` reads them through the session; tests give fixed ones.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
interface TerminalSource
{
    /**
     * Get the ФОП, which can be shown: the active first, then by name.
     *
     * @return list<array{id: int, full_name: string, short_name: string, is_active: bool}>
     */
    public function profiles(): array;

    /**
     * Get a ФОП's overview.
     *
     * @param int $profile The ФОП's id.
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function overview(int $profile): array;

    /**
     * Get a ФОП's quarter.
     *
     * @param int $profile The ФОП's id.
     * @param int $year
     * @param int $quarter
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function quarter(int $profile, int $year, int $quarter): array;
}
