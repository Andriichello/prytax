<?php

namespace PryTax\Console\Terminal;

use Core\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\select;

/**
 * Class TerminalCommand.
 *
 * What the terminal's commands share (`--user`, `--profile`, `--locale`, `--json`): the language (before the session is
 * open, for its errors: `--locale` when valid, else the acting user's, else the app's), the session through
 * the terminal's integration as its acting user (chosen with a select on a terminal, when several organizations have
 * it on), the run recorded on the integration, the read authorized, the output as one line of JSON, a file saved for
 * the person (`saveFile()`), and the errors, which say what to do, on stderr with a failure.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
abstract class TerminalCommand extends Command
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do.
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [];

    /**
     * Run the command with its session.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    abstract protected function readAs(TerminalSession $session): int;

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        try {
            // An error before the session is open is said in --locale, else in the acting user's language, else the app's
            App::setLocale(TerminalSession::earlyLocale($this->option('locale'), $this->option('user')));
            TerminalSession::localeOf($this->option('locale'));
            $session = TerminalSession::open($this->option('user'), $this->isOnTerminal() ? $this->chooseUser(...) : null);
            $session->recordUse((string) $this->getName());
            App::setLocale($session->locale($this->option('locale')));
            $this->validateOptions();

            foreach ($this->abilities as $model => $ability) {
                $session->authorize($ability, $model);
            }

            return $this->readAs($session);
        } catch (TerminalException $exception) {
            $this->output->getErrorStyle()->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }
    }

    /**
     * Refuse options, which aren't valid, before anything is read.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        //
    }

    /**
     * Determine if the command talks to a person at a terminal: interaction allowed, and stdin and stdout both a TTY.
     * Piped output and `--no-interaction` aren't, nor JSON.
     *
     * @return bool
     */
    protected function isOnTerminal(): bool
    {
        return $this->input->isInteractive()
            && !($this->hasOption('json') && $this->option('json'))
            && defined('STDIN') && defined('STDOUT')
            && stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    /**
     * Choose the acting user among those who can sign in.
     *
     * @param Collection<int, User> $users
     *
     * @return User
     */
    protected function chooseUser(Collection $users): User
    {
        $id = select(trans('terminal.choose_user'), $users->mapWithKeys(fn (User $user) => [$user->id => "$user->name <$user->email>"])->all());

        return $users->firstWhere('id', (int) $id);
    }

    /**
     * Print the data as JSON on one line, as `prytax:summary --json` does.
     *
     * @param array<string, mixed> $data
     *
     * @return void
     */
    protected function printJson(array $data): void
    {
        $this->output->writeln(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Save a file for the person (R5, `TerminalFiles`) under its name, never over another, and get its full path: where
     * `$output` says, else into the run's outbox when the launcher takes the files over (which then says where it
     * saved it), else into the folder the command runs in (or `storage/app/terminal/saved/`, saying that the folder can't
     * be written). Where it was written is said on stderr (stdout may be JSON), unless the launcher says it.
     *
     * @param string $name
     * @param string $bytes
     * @param string|null $output
     *
     * @return string
     * @throws TerminalException When it can't be written.
     */
    protected function saveFile(string $name, string $bytes, ?string $output = null): string
    {
        $files = TerminalFiles::fromEnvironment(getenv());
        $path = $files->save($name, $bytes, $output);

        if (trim((string) $output) !== '' || !$files->handsOver()) {
            $said = $files->fellBack === null
                ? trans('terminal.pdf.saved', ['path' => $path])
                : trans('terminal.pdf.saved_fallback', ['folder' => $files->fellBack, 'path' => $path]);
            $this->output->getErrorStyle()->writeln($said, OutputInterface::OUTPUT_RAW);
        }

        return $path;
    }

    /**
     * Print lines of plain text, as they are (no tags, no escape codes).
     *
     * @param list<string> $lines
     *
     * @return void
     */
    protected function printLines(array $lines): void
    {
        foreach ($lines as $line) {
            $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
        }
    }

    /**
     * Get the header line of a ФОП's screen, such as `PryTax · Коваленко О. П. · ФОП 3 група`.
     *
     * @param array{short_name: string, tax_group: string, is_active: bool} $profile
     * @param string|null $suffix
     *
     * @return string
     */
    protected function headerOf(array $profile, ?string $suffix = null): string
    {
        return TerminalText::title($profile, $suffix);
    }
}
