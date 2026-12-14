<?php

namespace PryTax\Console\Terminal;

use Closure;
use Core\Helpers\CurrentOrganization;
use Core\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PryTax\Helpers\CurrentProfile;
use PryTax\Models\Integration;
use PryTax\Models\Profile;
use PryTax\Services\Integrations\IntegrationLifecycle;

/**
 * Class TerminalSession.
 *
 * Who the terminal (`prytax:terminal`, `prytax:declaration`) acts as, and how (builds.md §8): only through an
 * organization's terminal integration, which is on (`Integration::TERMINAL`, which an owner turns on in Налаштування →
 * Інтеграції), as its acting user (the one chosen, else the one who turned it on), who must be able to sign in; `--user`
 * only chooses among the acting users when several organizations have it on. The ФОП are those the user may see and
 * the integration allows, named by id or part of its name (or the only one, or the only active one). Each read is
 * authorized by the user's policies as the API's is, and run in the organization and the ФОП **in a transaction,
 * which is always rolled back**: the services ensure tax periods and ЄСВ months as they go, and a read keeps nothing
 * (as the MCP server's `ReadTool`, whose matching of a ФОП's name it repeats with its own, translated messages). Each
 * run is recorded on the integration (`recordUse()`), which is read afresh on each reload and before each write
 * (`refresh()`); a write (`apiWrite()`) goes through the app's own API, in-process, only while the integration allows
 * changes, as a read only the API computes does (`apiRead()`).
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
     * @param Integration $integration The organization's terminal integration, which is on, as last read.
     */
    public function __construct(public readonly User $user, protected Integration $integration) {}

    /**
     * Open a session through the terminal integration, which is on: as its acting user; when several organizations
     * have it on, as the one named by e-mail, else the one `$choose` picks (a select, on a terminal). It refuses
     * while none is on, an e-mail of anyone else (saying whom it acts as), several without a way to choose (listing
     * them and `--user`), and an acting user who can't sign in (saying what the owner does).
     *
     * @param string|null $email
     * @param (Closure(Collection<int, User>): User)|null $choose
     *
     * @return static
     * @throws TerminalException
     */
    public static function open(?string $email, ?Closure $choose = null): static
    {
        $integrations = Integration::enabledOf(Integration::TERMINAL);
        $actors = $integrations->map(fn (Integration $integration) => self::actorOf($integration))->filter()->values();
        $email = mb_strtolower(trim((string) $email));

        if ($integrations->isEmpty()) {
            throw new TerminalException(trans('terminal.errors.off'));
        }

        if ($email !== '') {
            $integration = $integrations->first(fn (Integration $integration) => mb_strtolower((string) self::actorOf($integration)?->email) === $email)
                ?? throw new TerminalException(trans('terminal.errors.not_actor', ['email' => $email, 'users' => self::listOfUsers($actors)]));
        } elseif ($integrations->count() === 1) {
            $integration = $integrations->first();
        } elseif ($choose !== null && $actors->isNotEmpty()) {
            $chosen = $choose($actors);
            $integration = $integrations->first(fn (Integration $integration) => self::actorOf($integration)?->is($chosen));
        } else {
            throw new TerminalException(trans('terminal.errors.name_user', ['users' => self::listOfUsers($actors)]));
        }

        return new static(self::actorAbleToSignIn($integration), $integration);
    }

    /**
     * Get the integration the session acts through, as last read.
     *
     * @return Integration
     */
    public function integration(): Integration
    {
        return $this->integration;
    }

    /**
     * Determine whether the integration allowed changes when it was last read (at the start, on a reload, before a
     * write); a write reads it afresh anyway.
     *
     * @return bool
     */
    public function allowsWrites(): bool
    {
        return $this->integration->allowsWrites();
    }

    /**
     * Read the integration afresh, refusing to go on (`SessionEnded`) once it's turned off, acts as another user now,
     * or its user can't sign in any more.
     *
     * @return void
     * @throws SessionEnded
     */
    public function refresh(): void
    {
        $integration = Integration::of((int) $this->integration->organization_id, Integration::TERMINAL);

        if (!$integration->isEnabled()) {
            throw new SessionEnded(trans('terminal.errors.off'));
        }

        $actor = self::actorOf($integration);

        if ($actor === null || !$actor->canSignIn()) {
            throw new SessionEnded($actor === null ? trans('terminal.errors.no_actor') : trans('terminal.errors.suspended', ['email' => $actor->email]));
        }

        if (!$actor->is($this->user)) {
            throw new SessionEnded(trans('terminal.errors.actor_changed', ['email' => $actor->email]));
        }

        $this->integration = $integration;
    }

    /**
     * Record a run of the terminal on its integration: when, and the command's name (`prytax:terminal`). Called
     * outside any read, so that no rolled-back transaction takes it back; not audited, as Claude's calls aren't.
     *
     * @param string $command
     *
     * @return void
     */
    public function recordUse(string $command): void
    {
        app(IntegrationLifecycle::class)->recordUse($this->integration, $command);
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
     * Get the language an error raised before the session is open is said in (R1, fix 1a): the one asked for, when the
     * app has it; else the language of the integration's acting user, where one can be found (the one `--user` names
     * among the actors, else the actors' only language), while none is on (the terminal's turned off) the user who
     * would act (the one chosen, else the one who turned it on) or turned it off; else the app's (`app.locale`), as the
     * session's own language falls back to.
     *
     * @param string|null $asked `--locale`, which may not be valid.
     * @param string|null $email `--user`, which may name anyone.
     *
     * @return string
     */
    public static function earlyLocale(?string $asked, ?string $email = null): string
    {
        try {
            $locale = self::localeOf($asked);
        } catch (TerminalException) {
            $locale = null;
        }

        if ($locale !== null) {
            return $locale;
        }

        $actors = Integration::enabledOf(Integration::TERMINAL)->map(fn (Integration $integration) => self::actorOf($integration))->filter()->values();

        if ($actors->isEmpty()) {
            $actors = Integration::query()
                ->withoutGlobalScope(Integration::ORGANIZATION_SCOPE)
                ->where('kind', Integration::TERMINAL)
                ->whereNull('enabled_at')
                ->with(['actingUser', 'enabledBy', 'disabledBy'])
                ->get()
                ->map(fn (Integration $integration) => self::actorOf($integration) ?? $integration->disabledBy)
                ->filter()
                ->values();
        }

        $email = mb_strtolower(trim((string) $email));
        $named = $email === '' ? null : $actors->first(fn (User $user) => mb_strtolower((string) $user->email) === $email);
        $locales = ($named === null ? $actors : collect([$named]))->map(fn (User $user) => $user->preferredLocale())->filter()->unique()->values();

        return $locales->count() === 1 ? (string) $locales->first() : (string) config('app.locale');
    }

    /**
     * Get the name of the user's role in the organization (`owner`, `accountant`, `viewer`), or null.
     *
     * @return string|null
     */
    public function role(): ?string
    {
        $role = CurrentOrganization::run((int) $this->user->organization_id, fn () => $this->user->getRoleNames()->first());

        return is_string($role) && $role !== '' ? $role : null;
    }

    /**
     * Determine whether the user's role allows the ability on the model (a class, or an instance), as the API's
     * policies decide, in the user's organization.
     *
     * @param string $ability
     * @param class-string|object $model
     *
     * @return bool
     */
    public function may(string $ability, string|object $model): bool
    {
        return (bool) CurrentOrganization::run((int) $this->user->organization_id, fn () => $this->user->can($ability, $model));
    }

    /**
     * Refuse a write before anything is read or shown, unless the user's role allows it, with the terminal's own
     * message naming the role as the reason (`TerminalText::roleRefuses()`).
     *
     * @param string $ability
     * @param class-string|object $model
     * @param string $what What the role doesn't allow, as `TerminalText::roleRefuses()` takes it.
     *
     * @return void
     * @throws TerminalException
     */
    public function mayWrite(string $ability, string|object $model, string $what): void
    {
        if (!$this->may($ability, $model)) {
            throw new TerminalException(TerminalText::roleRefuses($what, $this->role()));
        }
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
     * Get the ФОП of the organization, which the user may see and the integration allows: the active first, then by
     * name.
     *
     * @return Collection<int, Profile>
     */
    public function profiles(): Collection
    {
        $allowed = $this->integration->profile_ids;

        return CurrentOrganization::run((int) $this->user->organization_id, fn () => Profile::query()
            ->index($this->user)
            ->when($allowed !== null, fn ($query) => $query->whereIn('id', $allowed))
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
     * @throws TerminalException When the integration doesn't allow the ФОП.
     */
    public function read(Profile $profile, Closure $read): mixed
    {
        if (!$this->integration->allowsProfile((int) $profile->id)) {
            throw new TerminalException(trans('terminal.errors.hidden_profile', ['id' => $profile->id]));
        }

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
     * Read through the app's own API, in-process, what only the API computes (`profiles/1/invoices/defaults`, a
     * receipt's `payments/preview`, which is a POST), as the user, in a transaction, which is always rolled back, and
     * get its answer; a file's bytes are read inside it. Changes aren't needed for it.
     *
     * @param string $path Under `/api/`, such as `profiles/1/invoices/defaults`.
     * @param array<string, mixed> $query
     * @param string $method
     * @param array<string, mixed>|null $body
     *
     * @return ApiAnswer
     * @throws TerminalException When the path is a ФОП's, which the integration doesn't allow.
     */
    public function apiRead(string $path, array $query = [], string $method = 'GET', ?array $body = null): ApiAnswer
    {
        $path = $this->apiPath($path);
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            return CurrentOrganization::run((int) $this->user->organization_id, fn () => app(TerminalApi::class)->call($this->user, $method, $path, $query, $body));
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Read an invoice's PDF through the app's own API (`GET profiles/{profile}/invoices/{id}/pdf`), as its page
     * downloads it: its primary document, or the generated PDF, which the API renders again from the snapshot when its
     * file is missing. Not rolled back, as the web app's GET isn't: a PDF rendered again stays attached to the invoice,
     * so the next read finds it rather than rendering (and storing) another file. Changes aren't needed for it.
     *
     * @param int $profile
     * @param int $invoice
     *
     * @return ApiAnswer A file's name, type and bytes, or a refusal (a draft's 404, a role's 403).
     * @throws TerminalException When the integration doesn't allow the ФОП.
     */
    public function invoicePdf(int $profile, int $invoice): ApiAnswer
    {
        $path = $this->apiPath("profiles/$profile/invoices/$invoice/pdf");

        return CurrentOrganization::run((int) $this->user->organization_id, fn () => app(TerminalApi::class)->call($this->user, 'GET', $path));
    }

    /**
     * Write through the app's own API, in-process, as the user (a POST, PUT, PATCH or DELETE), so that validation,
     * policies, period locks, numbering and the audit are the API's, and get its answer (a refusal too: a 403, 409 or
     * 422, with its message). The integration is read afresh first: turned off, it ends the session; without changes
     * allowed, nothing is sent. `SIGINT`, `SIGTERM` and `SIGHUP` are held back while the request runs, so a signal ends
     * the process before a write or after it with what the API stores after it (its idempotency key), never between.
     *
     * @param string $method
     * @param string $path Under `/api/`, such as `profiles/1/invoices/7/freeze`.
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers Such as `Idempotency-Key` or `If-Unmodified-Since`.
     *
     * @return ApiAnswer A policy's bare 403 with the terminal's own message, naming the role (`roleAnswer()`).
     * @throws SessionEnded When the integration is turned off meanwhile, or acts as another user now.
     * @throws TerminalException When changes aren't allowed, or the path is a ФОП's, which the integration doesn't
     *                           allow.
     */
    public function apiWrite(string $method, string $path, ?array $body = null, array $query = [], array $headers = []): ApiAnswer
    {
        $method = strtoupper($method);

        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException("A write is a POST, PUT, PATCH or DELETE, not $method.");
        }

        $this->refresh();

        if (!$this->integration->allowsWrites()) {
            throw new TerminalException(trans('terminal.errors.read_only'));
        }

        $path = $this->apiPath($path);
        $answer = self::withSignalsHeld(fn () => CurrentOrganization::run((int) $this->user->organization_id, fn () => app(TerminalApi::class)->call($this->user, $method, $path, $query, $body, $headers)));

        return $this->roleAnswer($answer);
    }

    /**
     * Run the callback with `SIGINT`, `SIGTERM` and `SIGHUP` blocked, and deliver any that arrived meanwhile once it has
     * returned (or thrown): a handler then runs, or the default action ends the process, right after it.
     *
     * @template TResult
     *
     * @param Closure(): TResult $callback
     *
     * @return TResult
     */
    protected static function withSignalsHeld(Closure $callback): mixed
    {
        if (!function_exists('pcntl_sigprocmask')) {
            return $callback();
        }

        $previous = [];
        pcntl_sigprocmask(SIG_BLOCK, [SIGINT, SIGTERM, SIGHUP], $previous);

        try {
            return $callback();
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, $previous);
        }
    }

    /**
     * Get the API's answer, where it is a policy's bare 403 («This action is unauthorized.», which the API doesn't
     * translate), with the terminal's own message instead, naming the user's role: the terminal shows only the writes a
     * status allows, so what is left to refuse is the role. Any other answer as it is.
     *
     * @param ApiAnswer $answer
     *
     * @return ApiAnswer
     */
    protected function roleAnswer(ApiAnswer $answer): ApiAnswer
    {
        $message = $answer->message();

        if ($answer->status !== 403 || ($message !== null && $message !== 'This action is unauthorized.')) {
            return $answer;
        }

        return new ApiAnswer(403, ['message' => TerminalText::roleRefuses('write', $this->role())], $answer->file);
    }

    /**
     * Get the path under `/api/`, refusing one the terminal doesn't reach: a ФОП's, which the integration doesn't
     * allow; and, as the code's own mistake, none, one going up, or the integrations (the terminal never changes its
     * own).
     *
     * @param string $path
     *
     * @return string
     * @throws TerminalException
     * @throws InvalidArgumentException
     */
    protected function apiPath(string $path): string
    {
        $path = trim((string) preg_replace('#^/?api/#', '', trim($path)), '/');

        if ($path === '' || str_contains($path, '..') || str_starts_with($path, 'organization/integrations')) {
            throw new InvalidArgumentException("The terminal doesn't reach /api/$path.");
        }

        if (preg_match('#^profiles/(\d+)(/|$)#', $path, $match) && !$this->integration->allowsProfile((int) $match[1])) {
            throw new TerminalException(trans('terminal.errors.hidden_profile', ['id' => $match[1]]));
        }

        return $path;
    }

    /**
     * Get the user the integration acts as: the one chosen, else the one who turned it on; null when that user is
     * gone.
     *
     * @param Integration $integration
     *
     * @return User|null
     */
    protected static function actorOf(Integration $integration): ?User
    {
        return $integration->acting_user_id !== null ? $integration->actingUser : $integration->enabledBy;
    }

    /**
     * Get the user the integration acts as, unless there's none or they can't sign in.
     *
     * @param Integration $integration
     *
     * @return User
     * @throws TerminalException
     */
    protected static function actorAbleToSignIn(Integration $integration): User
    {
        $actor = self::actorOf($integration) ?? throw new TerminalException(trans('terminal.errors.no_actor'));

        return $actor->canSignIn() ? $actor : throw new TerminalException(trans('terminal.errors.suspended', ['email' => $actor->email]));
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
