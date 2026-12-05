<?php

namespace PryTax\Console\Terminal;

use Closure;
use Core\Helpers\CurrentOrganization;
use Core\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PryTax\Helpers\CurrentProfile;
use PryTax\Models\Profile;
use PryTax\Services\Setup\SingleOrganization;

/**
 * Class TerminalSession.
 *
 * Who the terminal (`prytax:terminal`, `prytax:declaration`) reads as, and how: the acting user (named by e-mail, or
 * the only user of one person's installation, or the only one who can sign in, or one chosen from them), the ФОП that
 * user may see and the one named (by id or part of its name, or the only one, or the only active one), each read
 * authorized by the user's policies as the API's is, and each read run in the organization and the ФОП **in a
 * transaction, which is always rolled back**: the services ensure tax periods and ЄСВ months as they go, and the
 * terminal keeps nothing (as the MCP server's `ReadTool`, whose matching of a ФОП's name it repeats with its own,
 * translated messages).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class TerminalSession
{
    /**
     * TerminalSession constructor.
     *
     * @param User $user The acting user, who can sign in.
     */
    public function __construct(public readonly User $user) {}

    /**
     * Open a session as the user named by e-mail; else the only user of one person's installation; else the only
     * user who can sign in; else the one `$choose` picks of those who can (a select, on a terminal). Without a way to
     * choose, it refuses with the list of users and `--user`.
     *
     * @param string|null $email
     * @param (Closure(Collection<int, User>): User)|null $choose
     *
     * @return static
     * @throws TerminalException
     */
    public static function open(?string $email, ?Closure $choose = null): static
    {
        $users = User::query()->withoutGlobalScopes()->whereNull('deleted_at')->orderBy('id')->get();
        $email = mb_strtolower(trim((string) $email));

        if ($email !== '') {
            $user = $users->first(fn (User $user) => mb_strtolower((string) $user->email) === $email)
                ?? throw new TerminalException(trans('terminal.errors.no_user', ['email' => $email, 'users' => self::listOfUsers($users)]));

            return new static(self::ableToSignIn($user));
        }

        $account = app(SingleOrganization::class)->account();

        if ($account !== null) {
            return new static(self::ableToSignIn($account));
        }

        $able = $users->filter(fn (User $user) => $user->canSignIn())->values();

        return new static(match (true) {
            $able->isEmpty() => throw new TerminalException(trans('terminal.errors.no_users')),
            $able->count() === 1 => $able->first(),
            $choose !== null => self::ableToSignIn($choose($able)),
            default => throw new TerminalException(trans('terminal.errors.name_user', ['users' => self::listOfUsers($able)])),
        });
    }

    /**
     * Get the language of the session: the one asked for, which the app has, or else the user's own, or else the
     * app's.
     *
     * @param string|null $asked
     *
     * @return string
     * @throws TerminalException When the app has no such language.
     */
    public function locale(?string $asked = null): string
    {
        return self::localeOf($asked) ?? $this->user->preferredLocale() ?? (string) config('app.locale');
    }

    /**
     * Get the language asked for, when the app has it, or null when none is asked.
     *
     * @param string|null $asked
     *
     * @return string|null
     * @throws TerminalException When the app has no such language.
     */
    public static function localeOf(?string $asked): ?string
    {
        $asked = mb_strtolower(trim((string) $asked));
        $locales = config('api-core.locales', []);

        if ($asked === '') {
            return null;
        }

        return in_array($asked, $locales, true)
            ? $asked
            : throw new TerminalException(trans('terminal.errors.no_locale', ['locale' => $asked, 'locales' => implode(', ', $locales)]));
    }

    /**
     * Refuse, unless the user's role allows the ability on the model, as the API's policies do.
     *
     * @param string $ability
     * @param class-string $model
     *
     * @return void
     * @throws TerminalException
     */
    public function authorize(string $ability, string $model): void
    {
        if (!$this->user->can($ability, $model)) {
            throw new TerminalException(trans('terminal.errors.forbidden', ['user' => $this->user->name]));
        }
    }

    /**
     * Get the ФОП of the organization, which the user may see: the active first, then by name.
     *
     * @return Collection<int, Profile>
     */
    public function profiles(): Collection
    {
        return CurrentOrganization::run((int) $this->user->organization_id, fn () => Profile::query()
            ->index($this->user)
            ->orderByDesc('is_active')
            ->orderBy('full_name')
            ->get());
    }

    /**
     * Get the ФОП, which the name names: by id, by its full, short or English name, or by part of it; or the only
     * one, or the only active one, when none is named.
     *
     * @param string|null $name
     *
     * @return Profile
     * @throws TerminalException
     */
    public function profile(?string $name): Profile
    {
        $profiles = $this->profiles();
        $name = trim((string) $name);

        if ($name === '') {
            $active = $profiles->where('is_active', true);

            return match (true) {
                $profiles->count() === 1 => $profiles->first(),
                $active->count() === 1 => $active->first(),
                $profiles->isEmpty() => throw new TerminalException(trans('terminal.errors.no_profiles')),
                default => throw new TerminalException(trans('terminal.errors.name_profile', ['profiles' => $this->listOfProfiles($profiles)])),
            };
        }

        if (ctype_digit($name)) {
            return $profiles->firstWhere('id', (int) $name)
                ?? throw new TerminalException(trans('terminal.errors.no_profile_id', ['id' => $name, 'profiles' => $this->listOfProfiles($profiles)]));
        }

        $needle = mb_strtolower($name);
        $names = fn (Profile $profile) => array_map('mb_strtolower', array_filter([$profile->full_name, $profile->short_name, $profile->full_name_en]));
        $exact = $profiles->filter(fn (Profile $profile) => in_array($needle, $names($profile), true));
        $matches = $exact->isNotEmpty() ? $exact : $profiles->filter(fn (Profile $profile) => array_any($names($profile), fn (string $known) => str_contains($known, $needle)));

        return match ($matches->count()) {
            1 => $matches->first(),
            0 => throw new TerminalException(trans('terminal.errors.no_profile_name', ['name' => $name, 'profiles' => $this->listOfProfiles($profiles)])),
            default => throw new TerminalException(trans('terminal.errors.several_profiles', ['name' => $name, 'profiles' => $this->listOfProfiles($matches->values())])),
        };
    }

    /**
     * Run the read as the user, in the organization and the ФОП, in a transaction, which is always rolled back, and
     * get its result. The result must be plain data (arrays, strings, numbers), resolved inside the read.
     *
     * @template TResult
     *
     * @param Profile $profile
     * @param Closure(Profile): TResult $read
     *
     * @return TResult
     */
    public function read(Profile $profile, Closure $read): mixed
    {
        $previous = Auth::user();
        Auth::setUser($this->user);
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            return CurrentOrganization::run((int) $this->user->organization_id, fn () => CurrentProfile::run($profile, fn () => $read($profile)));
        } finally {
            $connection->rollBack();

            if ($previous !== null) {
                Auth::setUser($previous);
            } else {
                Auth::forgetUser();
            }
        }
    }

    /**
     * Get the user, unless they can't sign in.
     *
     * @param User $user
     *
     * @return User
     * @throws TerminalException
     */
    protected static function ableToSignIn(User $user): User
    {
        return $user->canSignIn() ? $user : throw new TerminalException(trans('terminal.errors.suspended', ['email' => $user->email]));
    }

    /**
     * Get the users as a list for a message, such as `olena@example.com (Олена Коваленко), …`.
     *
     * @param Collection<int, User> $users
     *
     * @return string
     */
    protected static function listOfUsers(Collection $users): string
    {
        return $users->map(fn (User $user) => "$user->email ($user->name)")->implode(', ');
    }

    /**
     * Get the ФОП as a list for a message, such as `#1 Коваленко Олена Петрівна, #4 Савчук Тарас Олегович (closed)`.
     *
     * @param Collection<int, Profile> $profiles
     *
     * @return string
     */
    protected function listOfProfiles(Collection $profiles): string
    {
        return $profiles
            ->map(fn (Profile $profile) => "#$profile->id $profile->full_name" . ($profile->is_active ? '' : ' (' . trans('terminal.closed') . ')'))
            ->implode(', ');
    }
}
