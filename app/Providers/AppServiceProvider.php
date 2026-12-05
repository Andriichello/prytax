<?php

namespace PryTax\Providers;

use Core\Http\Middleware\RequireUpdatedPassword;
use Core\Models\AuditLog;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connectors\SQLiteConnector;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Native\Desktop\Http\Middleware\PreventRegularBrowserAccess;
use PryTax\Helpers\Desktop;
use PryTax\Helpers\MorphMap;
use PryTax\Helpers\SqliteFunctions;
use PryTax\Http\Middleware\HandleIdempotencyKey;
use PryTax\Http\Middleware\ResolveProfile;
use PryTax\Listeners\SyncRolesAfterMigrations;
use PryTax\Models\Account;
use PryTax\Models\AccountMovement;
use PryTax\Models\AccountOpeningBalance;
use PryTax\Models\AccountRequisiteSet;
use PryTax\Models\AccountTransfer;
use PryTax\Models\Alert;
use PryTax\Models\ChargeType;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\ContractRate;
use PryTax\Models\EsvObligation;
use PryTax\Models\ExchangeRate;
use PryTax\Models\Holiday;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\InvoiceItem;
use PryTax\Models\InvoicePaymentSection;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\Project;
use PryTax\Models\RecoveryCode;
use PryTax\Models\Refund;
use PryTax\Models\TaxOpeningBalance;
use PryTax\Models\TaxPayment;
use PryTax\Models\TaxPaymentRequisite;
use PryTax\Models\TaxPeriod;
use PryTax\Models\TaxRule;
use PryTax\Models\TransferAllocation;
use PryTax\Services\Api\InProcessApi;
use PryTax\Services\Desktop\DatabaseRestore;
use PryTax\Services\Desktop\InstallationKey;
use PryTax\Services\Desktop\RecoveryKit;
use PryTax\Services\Setup\SingleOrganization;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Models of PryTax, which the morph map names by stable aliases (`models.invoices`): their permissions, files,
     * settings, sequences and audit log entries use them.
     *
     * @var array<int, class-string>
     */
    public const array MODELS = [
        Account::class,
        AccountMovement::class,
        AccountOpeningBalance::class,
        AccountRequisiteSet::class,
        AccountTransfer::class,
        Alert::class,
        ChargeType::class,
        Client::class,
        Contract::class,
        ContractRate::class,
        EsvObligation::class,
        ExchangeRate::class,
        Holiday::class,
        Integration::class,
        Invoice::class,
        InvoiceItem::class,
        InvoicePaymentSection::class,
        Payment::class,
        Profile::class,
        Project::class,
        RecoveryCode::class,
        Refund::class,
        TaxOpeningBalance::class,
        TaxPayment::class,
        TaxPaymentRequisite::class,
        TaxPeriod::class,
        TaxRule::class,
        TransferAllocation::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Every SQLite connection (the desktop app's) gets Unicode-aware LOWER(), UPPER() and LIKE, reconnections too
        $this->app->bind('db.connector.sqlite', fn () => new class extends SQLiteConnector
        {
            public function connect(array $config)
            {
                $pdo = parent::connect($config);
                SqliteFunctions::register($pdo);

                return $pdo;
            }
        });

        // The desktop installation's own key and its recovery kit, beside its database
        $this->app->singleton(InstallationKey::class, fn () => new InstallationKey((string) Desktop::databasePath()));
        $this->app->singleton(RecoveryKit::class, fn ($app) => new RecoveryKit($app->make(InstallationKey::class), (string) Desktop::databasePath(), $app->make(SingleOrganization::class)));
        $this->app->singleton(DatabaseRestore::class, fn ($app) => new DatabaseRestore($app->make(InstallationKey::class), (string) Desktop::databasePath()));

        // The desktop app (builds.md §4): NativePHP runs it in a window of its own on 127.0.0.1
        if (Desktop::isRunning()) {
            config([
                // Made on the installation's first launch, before anything encrypts with it; the bundle has none
                'app.key' => $this->app->make(InstallationKey::class)->resolve(config('app.key') ?: null),
                // The window's first screen registers the organization (builds.md §4.5)
                'prytax.registration' => true,
                // One person's computer, whose whole state may move to another (builds.md §4.11)
                'prytax.full_backups' => true,
                // One organization, signed in with a password alone (builds.md §1.4)
                'prytax.single_organization' => true,
                // Files, as a database store would be bound to the configured connection before NativePHP replaces it
                'cache.default' => 'file',
                'mail.default' => 'log',
                // The window's host and port, which are free ports NativePHP picks, sign in with the session
                'sanctum.stateful' => [...config('sanctum.stateful', []), Sanctum::$currentRequestHostPlaceholder],
            ]);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // api-core's own models are mapped by its provider, which boots first. A model left out of the map throws, rather
        // than writing its class name into a polymorphic column (backups.md §4.2)
        MorphMap::register(self::MODELS);
        Relation::requireMorphMap();

        $this->app['router']->aliasMiddleware(ResolveProfile::ALIAS, ResolveProfile::class);
        $this->app['router']->aliasMiddleware(HandleIdempotencyKey::ALIAS, HandleIdempotencyKey::class);

        // A change made through the API in-process (the terminal, Claude) names its user agent in its audit entries
        AuditLog::creating(fn (AuditLog $entry) => InProcessApi::tag($entry));

        // NativePHP's own connection to the desktop's database, which its provider defines in booting, with the settings
        // of the configured SQLite one (writers wait their turn)
        if (Desktop::isRunning() && config('database.connections.nativephp')) {
            config(['database.connections.nativephp' => [
                ...config('database.connections.nativephp'),
                ...Arr::only(config('database.connections.sqlite'), ['busy_timeout', 'journal_mode', 'synchronous', 'transaction_mode']),
            ]]);
            DB::purge('nativephp');
        }

        if (Desktop::isRunning()) {
            // The desktop app's roles follow its migrations, which NativePHP runs on the first launch and after updates
            Event::listen([MigrationsEnded::class, NoPendingMigrations::class], SyncRolesAfterMigrations::class);

            // Only the window (its cookie or secret) reaches the app on 127.0.0.1, not other programs or web pages:
            // NativePHP pushes this guard onto a kernel of its own (the concrete class), never the app's
            $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel) {
                if ($kernel instanceof Kernel) {
                    $kernel->prependMiddleware(PreventRegularBrowserAccess::class);
                }
            });
        }

        // The profile is looked up within the organization, which api-core's middleware sets before it
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel) {
            if ($kernel instanceof Kernel) {
                $kernel->addToMiddlewarePriorityAfter(RequireUpdatedPassword::class, ResolveProfile::class);
            }
        });
    }
}
