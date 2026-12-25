<?php

namespace PryTax\Services\Setup;

use Core\Models\Organization;
use Core\Models\User;
use Core\Notifications\InvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PryTax\Exceptions\ArchiveRefusedException;
use PryTax\Models\RecoveryCode;

/**
 * Class SingleOrganization.
 *
 * One person's installation (`prytax.single_organization`, builds.md §1.4): the desktop app, a web app on this
 * computer, or a server kept for one person. It has one organization, registered with a password alone: a made-up id
 * (`k3x-9qa-w7m`) is its name and its owner's e-mail (`k3x-9qa-w7m@prytax.invalid`, a domain, which never delivers).
 * While it has one user, the password alone signs in, and someone invited counts only once they join; from then on the
 * e-mail is asked too, so an owner gives their real one before inviting. A forgotten password is set again with the
 * recovery code, which the recovery kit keeps, or with the installation's key, as nothing else could prove it's theirs,
 * however many users there are.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Services\Setup
 */
class SingleOrganization
{
    /**
     * The domain of the made-up e-mails, reserved by the standards, so nothing is ever delivered.
     *
     * @var string
     */
    public const string DOMAIN = 'prytax.invalid';

    /**
     * SingleOrganization constructor.
     *
     * @param OrganizationRegistrar $registrar
     */
    public function __construct(protected OrganizationRegistrar $registrar) {}

    /**
     * Determine whether the installation is one person's.
     *
     * @return bool
     */
    public function isOn(): bool
    {
        return (bool) config('prytax.single_organization');
    }

    /**
     * Determine whether an organization may be registered here: one person's installation registers its only one
     * while it has none yet, whether registration is on or not (its first visit chooses the password); any other
     * installation when registration is on.
     *
     * @return bool
     */
    public function allowsRegistration(): bool
    {
        if ($this->isOn()) {
            return !Organization::query()->withTrashed()->exists();
        }

        return (bool) config('prytax.registration');
    }

    /**
     * Get the account, which the password alone signs into: the only user of the only organization, or null, when
     * the installation isn't one person's, or has more (a restored one may). Someone invited, who hasn't joined yet,
     * can't sign in, so they don't count.
     *
     * @return User|null
     */
    public function account(): ?User
    {
        if (!$this->isOn() || Organization::query()->count() !== 1) {
            return null;
        }

        $users = User::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNotNull('email_verified_at')->limit(2)->get();

        return $users->count() === 1 ? $users->first() : null;
    }

    /**
     * Register the organization and its owner with a password alone, with the ФОП of backup archives, if any, and
     * give the owner a recovery code.
     *
     * @param string $password
     * @param string $locale
     * @param list<array{path: string, password?: string|null, name?: string}> $archives
     *
     * @return User
     * @throws ValidationException When an organization exists already.
     * @throws ArchiveRefusedException
     */
    public function register(string $password, string $locale = 'uk', array $archives = []): User
    {
        return DB::transaction(function () use ($password, $locale, $archives) {
            if (Organization::query()->withTrashed()->exists()) {
                throw ValidationException::withMessages(['password' => [__('PryTax here has its organization already: sign in.')]]);
            }

            $id = $this->uniqueId();
            $user = $this->registrar->register($id, 'PryTax', $this->emailOf($id), $password, $locale, $archives);
            $this->codeOf($user);

            return $user;
        });
    }

    /**
     * Get the user's recovery code, made when they have none.
     *
     * @param User $user
     *
     * @return RecoveryCode
     */
    public function codeOf(User $user): RecoveryCode
    {
        return RecoveryCode::query()->firstOrCreate(['user_id' => $user->id], ['code' => RecoveryCode::generate()]);
    }

    /**
     * Determine whether an e-mail is a made-up one, which its owner never chose and nothing is delivered to.
     *
     * @param string $email
     *
     * @return bool
     */
    public static function isMadeUp(string $email): bool
    {
        return str_ends_with(Str::lower($email), '@' . self::DOMAIN);
    }

    /**
     * Make sure that the owner knows the e-mail, which signing in asks for once the person they invite joins: a
     * made-up one would lock them out.
     *
     * @param User $inviter
     *
     * @return void
     * @throws ValidationException While their e-mail is made up.
     */
    public function ensureMayInvite(User $inviter): void
    {
        if ($this->isOn() && self::isMadeUp($inviter->email)) {
            throw ValidationException::withMessages(['own_email' => [__('Enter your own e-mail first: once the person joins, signing in asks for it.')]]);
        }
    }

    /**
     * Set the e-mail, which the owner signs in with. It stays verified, as an unverified account is one, which hasn't
     * joined yet, and their password proved who they are.
     *
     * @param User $owner
     * @param string $email
     *
     * @return User
     */
    public function changeEmail(User $owner, string $email): User
    {
        // A new e-mail is unverified when it's saved, so it's verified after
        return DB::transaction(function () use ($owner, $email) {
            $owner->forceFill(['email' => Str::lower($email)])->save();
            $owner->forceFill(['email_verified_at' => now()])->save();

            return $owner;
        });
    }

    /**
     * Determine whether the installation's e-mails reach anyone: the log, which the desktop app and Docker's settings
     * write them to, does not.
     *
     * @return bool
     */
    public function sendsMail(): bool
    {
        return !in_array(config('mail.default'), [null, 'log', 'array'], true);
    }

    /**
     * Determine whether an owner hands the invitations over themselves, as no e-mail would bring them. Not with
     * several organizations: whoever opens the link proves the e-mail is theirs, and takes that person's accounts elsewhere.
     *
     * @return bool
     */
    public function handsInvitationsOver(): bool
    {
        return $this->isOn() && !$this->sendsMail() && Organization::query()->count() <= 1;
    }

    /**
     * Get the link of a person's invitation, as its e-mail has it.
     *
     * @param User $invited
     *
     * @return string
     */
    public function invitationLink(User $invited): string
    {
        return (new InvitationNotification)->url($invited);
    }

    /**
     * Set a new password with a recovery code, for the user it belongs to, or with the installation's key, for its
     * owner (the first, when there are several), and get the account; its other sessions' "remember me" ends with it.
     *
     * @param string $secret The recovery code (as typed, dashes and case aside) or the key (`base64:…`).
     * @param string $password
     *
     * @return User
     * @throws ValidationException When the secret is neither, or the account may not sign in.
     */
    public function resetPassword(string $secret, string $password): User
    {
        $user = $this->isOn() ? $this->userOf($secret) : null;

        if ($user === null || !$user->canSignIn()) {
            throw ValidationException::withMessages(['secret' => [__('The recovery code or key isn\'t right.')]]);
        }

        $user->forceFill(['password' => $password, 'password_updated_at' => now(), 'remember_token' => Str::random(60)])->save();

        return $user;
    }

    /**
     * Get the user, whose password a secret sets: the recovery code's, or, with the installation's key, the owner.
     *
     * @param string $secret
     *
     * @return User|null
     */
    protected function userOf(string $secret): ?User
    {
        $users = User::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNotNull('email_verified_at')->orderBy('id');

        if (hash_equals((string) config('app.key'), trim($secret))) {
            return $this->account() ?? $users->whereHas('roles', fn ($query) => $query->where('name', 'owner'))->first();
        }

        $typed = RecoveryCode::normalize($secret);
        $code = $typed === '' ? null : RecoveryCode::query()->get()
            ->first(fn (RecoveryCode $code) => hash_equals(RecoveryCode::normalize($code->code), $typed));

        return $code === null ? null : $users->whereKey($code->user_id)->first();
    }

    /**
     * Make up the installation's id, which no account's e-mail has: `k3x-9qa-w7m`, nine random characters in lower
     * case, as e-mails are kept in lower case and the organization's name must match.
     *
     * @return string
     */
    protected function uniqueId(): string
    {
        do {
            $id = implode('-', str_split(Str::lower(Str::random(9)), 3));
        } while (User::query()->withoutGlobalScopes()->where('email', $this->emailOf($id))->exists());

        return $id;
    }

    /**
     * Get the owner's e-mail of an id: `k3x-9qa-w7m@prytax.invalid`.
     *
     * @param string $id
     *
     * @return string
     */
    protected function emailOf(string $id): string
    {
        return $id . '@' . self::DOMAIN;
    }
}
