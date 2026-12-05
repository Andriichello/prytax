<?php

namespace PryTax\Models;

use Carbon\Carbon;
use Core\Models\BaseModel;
use Core\Models\Traits\Audited;
use Core\Models\Traits\BelongsToOrganization;
use Core\Models\User;
use Database\Factories\IntegrationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use PryTax\Queries\TenantQuery;

/**
 * Class Integration.
 *
 * An organization's integration with a tool (builds.md §7, §8): Claude over MCP, or the terminal (`prytax:terminal`
 * and its commands). Off until its owner turns it on in Налаштування → Інтеграції, which records who did it and when.
 * While on, the tool reads as its acting user (the one who turned it on, unless another is chosen), within the chosen
 * ФОП (all, unless some are), and, once an owner allows it too (who and when), changes data as that user may.
 * Claude's opens with its connection's key; the terminal runs inside the app and has none. What its other side last
 * did (connected, called) is kept too, outside the audit log.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $kind
 * @property Carbon|null $enabled_at
 * @property int|null $enabled_by_user_id
 * @property Carbon|null $disabled_at
 * @property int|null $disabled_by_user_id
 * @property int|null $acting_user_id
 * @property list<int>|null $profile_ids Null for every ФОП of the organization.
 * @property Carbon|null $writes_enabled_at When it was allowed to change data, or null: it only reads.
 * @property int|null $writes_enabled_by_user_id
 * @property string|null $key
 * @property string|null $key_hash
 * @property Carbon|null $key_created_at
 * @property Carbon|null $last_connected_at
 * @property array{name?: string, version?: string}|null $last_client
 * @property Carbon|null $last_used_at
 * @property string|null $last_tool
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $enabledBy
 * @property-read User|null $disabledBy
 * @property-read User|null $actingUser
 * @property-read User|null $writesEnabledBy
 *
 * @method static TenantQuery query()
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Models
 */
#[UseFactory(IntegrationFactory::class)]
class Integration extends BaseModel
{
    use Audited;
    use BelongsToOrganization;

    /** @use HasFactory<IntegrationFactory> */
    use HasFactory;

    /**
     * Claude, over MCP: a local server, which Claude Code or Claude Desktop starts (`mcp:start prytax`).
     *
     * @var string
     */
    public const string CLAUDE = 'claude';

    /**
     * The terminal: `prytax:terminal` and its commands, run inside the app (`./start terminal`), without a key.
     *
     * @var string
     */
    public const string TERMINAL = 'terminal';

    /**
     * The kinds of integrations.
     *
     * @var list<string>
     */
    public const array KINDS = [self::CLAUDE, self::TERMINAL];

    /**
     * The attributes that are mass-assignable: its configuration; turning it on and off, and its key, are recorded
     * apart.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'acting_user_id',
        'profile_ids',
    ];

    /**
     * The attributes, which are never shown: the key comes only with its connection, to its owner.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'key',
        'key_hash',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'enabled_at' => 'datetime',
        'disabled_at' => 'datetime',
        'writes_enabled_at' => 'datetime',
        'profile_ids' => 'array',
        'key' => 'encrypted',
        'key_created_at' => 'datetime',
        'last_connected_at' => 'datetime',
        'last_client' => 'array',
        'last_used_at' => 'datetime',
    ];

    /**
     * Get the organization's integration of the kind: the stored one, or a new one, which is off.
     *
     * @param int $organizationId
     * @param string $kind
     *
     * @return self
     */
    public static function of(int $organizationId, string $kind): self
    {
        $integration = static::query()
            ->withoutGlobalScope(self::ORGANIZATION_SCOPE)
            ->where('organization_id', $organizationId)
            ->where('kind', $kind)
            ->first();

        if ($integration === null) {
            $integration = new static;
            $integration->forceFill(['organization_id' => $organizationId, 'kind' => $kind]);
        }

        return $integration;
    }

    /**
     * Get the integrations of the kind, which are on, in whichever organization, oldest first, with their users.
     *
     * @param string $kind
     *
     * @return Collection<int, self>
     */
    public static function enabledOf(string $kind): Collection
    {
        return static::query()
            ->withoutGlobalScope(self::ORGANIZATION_SCOPE)
            ->where('kind', $kind)
            ->whereNotNull('enabled_at')
            ->with(['enabledBy', 'actingUser'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Get the integration, which the key opens, in whichever organization, or null.
     *
     * @param string $key
     *
     * @return self|null
     */
    public static function ofKey(string $key): ?self
    {
        return static::query()
            ->withoutGlobalScope(self::ORGANIZATION_SCOPE)
            ->where('key_hash', self::hashOf($key))
            ->first();
    }

    /**
     * Get the hash of a key, which finds its integration.
     *
     * @param string $key
     *
     * @return string
     */
    public static function hashOf(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * Determine whether it's on.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->enabled_at !== null;
    }

    /**
     * Determine whether its other side may change data too.
     *
     * @return bool
     */
    public function allowsWrites(): bool
    {
        return $this->writes_enabled_at !== null;
    }

    /**
     * Get the user, as whom its other side reads: the one chosen, else the one who turned it on.
     *
     * @return User|null
     */
    public function actor(): ?User
    {
        return $this->actingUser ?? $this->enabledBy;
    }

    /**
     * Determine whether its other side may see the ФОП.
     *
     * @param int $profileId
     *
     * @return bool
     */
    public function allowsProfile(int $profileId): bool
    {
        return $this->profile_ids === null || in_array($profileId, $this->profile_ids, true);
    }

    /**
     * Get the user, who turned it on.
     *
     * @return BelongsTo
     */
    public function enabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enabled_by_user_id');
    }

    /**
     * Get the user, who turned it off.
     *
     * @return BelongsTo
     */
    public function disabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disabled_by_user_id');
    }

    /**
     * Get the user, who allowed it to change data.
     *
     * @return BelongsTo
     */
    public function writesEnabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'writes_enabled_by_user_id');
    }

    /**
     * Get the user chosen to read as.
     *
     * @return BelongsTo
     */
    public function actingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }

    /**
     * Get the attributes, which the audit log leaves out: what its other side last did, which isn't a change of it.
     *
     * @return array<int, string>
     */
    public function auditExcluded(): array
    {
        return ['last_connected_at', 'last_client', 'last_used_at', 'last_tool'];
    }

    /**
     * Create a new Eloquent query builder for the model.
     *
     * @param mixed $query
     *
     * @return TenantQuery
     */
    public function newEloquentBuilder($query): TenantQuery
    {
        return new TenantQuery($query);
    }
}
