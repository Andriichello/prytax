<?php

namespace PryTax\Console\Terminal;

use Illuminate\Filesystem\Filesystem;

/**
 * Class TerminalFiles.
 *
 * Where a file the terminal saves for the person lands (R5: an invoice's PDF), under its own name (cleaned, so that
 * it never leaves its folder), never over a file there (`name (2).pdf`, `name (3).pdf`, …). Run by the launcher
 * (`./start`, which sets `PRYTAX_TERMINAL_HANDOVER=1` beside the run's `PRYTAX_TERMINAL_RUN`): into the run's outbox,
 * `storage/app/terminal/outbox/<run>/`, which the launcher moves into the folder it was started from and removes; the
 * full-screen app, which can't end there, hands over: it keeps where it is (`keepResume()`, beside the outbox) and
 * exits with `HANDOVER` (75), and the launcher starts it again with `--resume`, which takes that state back
 * (`takeResume()`), and the names as saved (`PRYTAX_TERMINAL_SAVED`, one a line: `saved()`). Run any other way: into the
 * folder the command runs in when it can be written, else into `storage/app/terminal/saved/`. Outboxes and states older
 * than a day (a run that died) are removed whenever an outbox is made.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class TerminalFiles
{
    /**
     * The exit code of the full-screen app handing over to the launcher (`EX_TEMPFAIL`), which then moves the files
     * and starts it again with `--resume`.
     *
     * @var int
     */
    public const int HANDOVER = 75;

    /**
     * How long an outbox (or a state) is kept, when its run died, in seconds.
     *
     * @var int
     */
    public const int KEPT_FOR = 86400;

    /**
     * The longest file name, in bytes, as most file systems allow.
     *
     * @var int
     */
    protected const int LONGEST_NAME = 255;

    /**
     * The folder the command runs in, when the last file saved went into `storage/app/terminal/saved/` because that
     * folder can't be written (so the message says why); else null.
     *
     * @var string|null
     */
    public ?string $fellBack = null;

    /**
     * TerminalFiles constructor.
     *
     * @param array<string, string|false> $env The environment (`PRYTAX_TERMINAL_HANDOVER`, `PRYTAX_TERMINAL_RUN`,
     *                                         `PRYTAX_TERMINAL_SAVED`).
     * @param string|null $directory The folder the command runs in, or null when it is unknown.
     * @param string $storage The terminal's own folder, `storage/app/terminal`.
     * @param int|null $now The time now (a Unix timestamp), for the outboxes' age; now by default.
     */
    public function __construct(protected array $env, protected ?string $directory, protected string $storage, protected ?int $now = null) {}

    /**
     * Get the files of a run in the environment, in the folder the command runs in.
     *
     * @param array<string, string|false> $env
     *
     * @return self
     */
    public static function fromEnvironment(array $env): self
    {
        $directory = getcwd();

        return new self($env, $directory === false ? null : $directory, storage_path('app/terminal'));
    }

    /**
     * Get the run's id, which the launcher marks it with, when it is one (letters, digits, `.`, `_`, `-`), or null.
     *
     * @return string|null
     */
    public function run(): ?string
    {
        $run = trim((string) ($this->env['PRYTAX_TERMINAL_RUN'] ?? ''));

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $run) && !str_contains($run, '..') ? $run : null;
    }

    /**
     * Determine whether the launcher takes the files over: run by it, with a run's id, handing over.
     *
     * @return bool
     */
    public function handsOver(): bool
    {
        return trim((string) ($this->env['PRYTAX_TERMINAL_HANDOVER'] ?? '')) === '1' && $this->run() !== null;
    }

    /**
     * Save the file under its name, never over another, and get its full path: where `$output` says (a folder, or a
     * file's path, which must not exist yet), else into the run's outbox when the launcher takes the files over, else
     * into the folder the command runs in when it can be written, else into `storage/app/terminal/saved/` (`fellBack`
     * then names the folder that couldn't be written).
     *
     * @param string $name The file's name, as `nameOf()` cleans it.
     * @param string $bytes
     * @param string|null $output
     *
     * @return string
     * @throws TerminalException When it can't be written.
     */
    public function save(string $name, string $bytes, ?string $output = null): string
    {
        $output = $output === null ? '' : trim($output);
        $this->fellBack = null;

        if ($output !== '') {
            $output = $this->absolute($output);

            return is_dir($output) ? $this->writeNew($output, $name, $bytes) : $this->writeAt($output, $bytes);
        }

        if ($this->handsOver()) {
            return $this->writeNew($this->outbox(), $name, $bytes);
        }

        if ($this->directory !== null && is_dir($this->directory) && is_writable($this->directory)) {
            return $this->writeNew($this->directory, $name, $bytes);
        }

        $path = $this->writeNew($this->folder("$this->storage/saved"), $name, $bytes);
        $this->fellBack = $this->directory;

        return $path;
    }

    /**
     * Keep the full-screen app's state for its start again (`--resume`), beside the run's outbox.
     *
     * @param array<string, mixed> $state Plain data, as `TerminalApp::place()` gives it.
     *
     * @return void
     * @throws TerminalException When it isn't run by the launcher, or it can't be written.
     */
    public function keepResume(array $state): void
    {
        $path = $this->resumePath() ?? throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => "$this->storage/outbox"]));
        $this->outbox();

        if (file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
            throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => $path]));
        }
    }

    /**
     * Take back the state the run's app kept when it handed over, deleting it: null when there is none, or it isn't
     * one (then the app starts as usual).
     *
     * @return array<string, mixed>|null
     */
    public function takeResume(): ?array
    {
        $path = $this->resumePath();

        if ($path === null || !is_file($path)) {
            return null;
        }

        $state = json_decode((string) file_get_contents($path), true);
        @unlink($path);

        return is_array($state) && !array_is_list($state) ? $state : null;
    }

    /**
     * Get the files the launcher saved for the run's app before it started it again, as it said them (`./name.pdf`),
     * one a line of `PRYTAX_TERMINAL_SAVED`.
     *
     * @return list<string>
     */
    public function saved(): array
    {
        $lines = preg_split('/\R/u', (string) ($this->env['PRYTAX_TERMINAL_SAVED'] ?? '')) ?: [];

        return array_values(array_filter(array_map(fn (string $line) => trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $line)), $lines), fn (string $line) => $line !== ''));
    }

    /**
     * Get a file's name, which can be written only into the folder it is meant for: no folder (`/`, `\`), no control
     * characters, nothing hidden (leading dots) and not `.` or `..`, at most 255 bytes (its extension kept); the
     * fallback (cleaned too) when nothing is left of it, or `invoice.pdf`.
     *
     * @param string|null $name
     * @param string|null $fallback
     *
     * @return string
     */
    public static function nameOf(?string $name, ?string $fallback = null): string
    {
        foreach ([$name, $fallback, 'invoice.pdf'] as $candidate) {
            $clean = trim((string) preg_replace('#[/\\\\\x00-\x1F\x7F]#u', '_', mb_scrub((string) $candidate, 'UTF-8')));
            $clean = ltrim($clean, '. ');

            if ($clean === '' || trim($clean, '._ ') === '') {
                continue;
            }

            return self::shortened($clean, self::LONGEST_NAME);
        }

        return 'invoice.pdf';
    }

    /**
     * Get the name of the free file `name`, `name (2).ext`, `name (3).ext`, … for the number given (1 for the name).
     *
     * @param string $name
     * @param int $number
     *
     * @return string
     */
    public static function numbered(string $name, int $number): string
    {
        if ($number <= 1) {
            return $name;
        }

        $dot = strrpos($name, '.');
        [$base, $extension] = $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
        $suffix = " ($number)$extension";

        return self::shortened($base, self::LONGEST_NAME - strlen($suffix)) . $suffix;
    }

    /**
     * Remove the outboxes (and states) older than a day, but the run's own: what a run, which died, left.
     *
     * @return void
     */
    public function sweep(): void
    {
        $outboxes = "$this->storage/outbox";
        $before = ($this->now ?? time()) - self::KEPT_FOR;
        $run = $this->run();
        $filesystem = new Filesystem;

        foreach (is_dir($outboxes) ? (scandir($outboxes) ?: []) : [] as $entry) {
            $path = "$outboxes/$entry";

            if (in_array($entry, ['.', '..'], true) || ($run !== null && in_array($entry, [$run, "$run.resume.json"], true))) {
                continue;
            }

            $modified = @filemtime($path);

            if ($modified === false || $modified >= $before) {
                continue;
            }

            if (is_dir($path) && !is_link($path)) {
                $filesystem->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
    }

    /**
     * Get the run's outbox, made (with the old ones removed) when it isn't there yet.
     *
     * @return string
     * @throws TerminalException
     */
    protected function outbox(): string
    {
        $outbox = "$this->storage/outbox/" . ($this->run() ?? throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => "$this->storage/outbox"])));

        if (!is_dir($outbox)) {
            $this->sweep();
        }

        return $this->folder($outbox);
    }

    /**
     * Get the path of the run's state for `--resume`, or null without a run.
     *
     * @return string|null
     */
    protected function resumePath(): ?string
    {
        $run = $this->run();

        return $run === null ? null : "$this->storage/outbox/$run.resume.json";
    }

    /**
     * Get the folder, made when it isn't there.
     *
     * @param string $folder
     *
     * @return string
     * @throws TerminalException
     */
    protected function folder(string $folder): string
    {
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => $folder]));
        }

        return $folder;
    }

    /**
     * Write the file into the folder under its name, or the first of `name (2).ext`, … that is free, and get its path.
     *
     * @param string $folder
     * @param string $name
     * @param string $bytes
     *
     * @return string
     * @throws TerminalException
     */
    protected function writeNew(string $folder, string $name, string $bytes): string
    {
        $folder = rtrim($this->absolute($folder), '/');

        for ($number = 1; $number < 1000; $number++) {
            $path = $folder . '/' . self::numbered($name, $number);

            if (file_exists($path) || is_link($path)) {
                continue;
            }

            return $this->writeAt($path, $bytes);
        }

        throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => "$folder/$name"]));
    }

    /**
     * Write the file at the path, which must not exist yet (opened exclusively, so that nothing is written over), and
     * get its path.
     *
     * @param string $path
     * @param string $bytes
     *
     * @return string
     * @throws TerminalException
     */
    protected function writeAt(string $path, string $bytes): string
    {
        if (file_exists($path) || is_link($path)) {
            throw new TerminalException(trans('terminal.pdf.exists', ['path' => $path]));
        }

        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => $path]));
        }

        try {
            $written = fwrite($handle, $bytes);
        } finally {
            fclose($handle);
        }

        if ($written !== strlen($bytes)) {
            @unlink($path);

            throw new TerminalException(trans('terminal.pdf.not_saved', ['path' => $path]));
        }

        @chmod($path, 0644);

        return $path;
    }

    /**
     * Get the path as an absolute one, against the folder the command runs in.
     *
     * @param string $path
     *
     * @return string
     */
    protected function absolute(string $path): string
    {
        return str_starts_with($path, '/') || $this->directory === null ? $path : rtrim($this->directory, '/') . '/' . $path;
    }

    /**
     * Shorten the name to the bytes, keeping its extension and whole characters.
     *
     * @param string $name
     * @param int $bytes
     *
     * @return string
     */
    protected static function shortened(string $name, int $bytes): string
    {
        if (strlen($name) <= $bytes) {
            return $name;
        }

        $dot = strrpos($name, '.');
        $extension = $dot === false || $dot === 0 || strlen($name) - $dot > 16 ? '' : substr($name, $dot);

        return rtrim(mb_strcut(substr($name, 0, strlen($name) - strlen($extension)), 0, max(1, $bytes - strlen($extension)), 'UTF-8')) . $extension;
    }
}
