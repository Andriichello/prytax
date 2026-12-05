<?php

namespace PryTax\Http\Controllers;

use Core\Http\Controllers\CrudController;
use Core\Http\Requests\Crud\IndexRequest;
use Core\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PryTax\Http\Requests\Integrations\ConfigureIntegrationRequest;
use PryTax\Http\Requests\Integrations\IntegrationRequest;
use PryTax\Http\Resources\IntegrationCollection;
use PryTax\Http\Resources\IntegrationResource;
use PryTax\Models\Integration;
use PryTax\Policies\IntegrationPolicy;
use PryTax\Repositories\IntegrationRepository;
use PryTax\Services\Integrations\ClaudeConnection;
use PryTax\Services\Integrations\ClaudeProbe;
use PryTax\Services\Integrations\IntegrationLifecycle;

/**
 * Class IntegrationController.
 *
 * The organization's integrations on Налаштування → Інтеграції, for its owners. Claude's (builds.md §7): its state
 * (off until one turns it on), turning it on and off and configuring it (`PUT`), a new key, the connection to paste
 * into Claude Code or Claude Desktop (only while it's on), and the probe of this computer's Claude configs. The
 * terminal's (§8): its state, and turning it on and off and configuring it (`PUT`); it runs inside the app, so it has
 * no key, connection or probe.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Http\Controllers
 */
class IntegrationController extends CrudController
{
    /**
     * Resource class for one integration.
     *
     * @var string
     */
    protected string $resourceClass = IntegrationResource::class;

    /**
     * Collection class for a list of integrations.
     *
     * @var string
     */
    protected string $collectionClass = IntegrationCollection::class;

    /**
     * Operations of the controller, by name, with their requests.
     *
     * @var array<string, class-string>
     */
    protected array $operations = [
        'claude' => IndexRequest::class,
        'configure' => ConfigureIntegrationRequest::class,
        'terminal' => IndexRequest::class,
        'configureTerminal' => ConfigureIntegrationRequest::class,
        'rekey' => IntegrationRequest::class,
        'connection' => IntegrationRequest::class,
        'probe' => IntegrationRequest::class,
    ];

    /**
     * IntegrationController constructor.
     *
     * @param IntegrationPolicy $policy
     * @param IntegrationRepository $repository
     * @param IntegrationLifecycle $integrations
     */
    public function __construct(IntegrationPolicy $policy, IntegrationRepository $repository, protected IntegrationLifecycle $integrations)
    {
        parent::__construct($policy, $repository);
    }

    /**
     * Register the controller's routes, in the group of the organization's.
     *
     * @return void
     */
    public static function routes(): void
    {
        Route::get('integrations/claude', [static::class, 'claude'])->name('integrations.claude.show');
        Route::put('integrations/claude', [static::class, 'configure'])->name('integrations.claude.update');
        Route::post('integrations/claude/key', [static::class, 'rekey'])->name('integrations.claude.key');
        Route::get('integrations/claude/connection', [static::class, 'connection'])->name('integrations.claude.connection');
        Route::post('integrations/claude/probe', [static::class, 'probe'])->name('integrations.claude.probe');
        Route::get('integrations/terminal', [static::class, 'terminal'])->name('integrations.terminal.show');
        Route::put('integrations/terminal', [static::class, 'configureTerminal'])->name('integrations.terminal.update');
    }

    /**
     * Handle the `claude` operation: the organization's Claude integration, off when it has none.
     *
     * @param IndexRequest $request
     *
     * @return ApiResponse
     */
    protected function handleClaude(IndexRequest $request): ApiResponse
    {
        return $this->asResourceResponse($this->integrationOf($request->orgId()));
    }

    /**
     * Handle the `configure` operation: turn Claude on or off (who and when, a key the first time), and choose its
     * acting user and ФОП.
     *
     * @param ConfigureIntegrationRequest $request
     *
     * @return ApiResponse
     */
    protected function handleConfigure(ConfigureIntegrationRequest $request): ApiResponse
    {
        return $this->configured($request, Integration::CLAUDE);
    }

    /**
     * Handle the `terminal` operation: the organization's terminal integration, off when it has none.
     *
     * @param IndexRequest $request
     *
     * @return ApiResponse
     */
    protected function handleTerminal(IndexRequest $request): ApiResponse
    {
        return $this->asResourceResponse($this->integrationOf($request->orgId(), Integration::TERMINAL));
    }

    /**
     * Handle the `configureTerminal` operation: turn the terminal on or off (who and when), allow it changes, and
     * choose its acting user and ФОП.
     *
     * @param ConfigureIntegrationRequest $request
     *
     * @return ApiResponse
     */
    protected function handleConfigureTerminal(ConfigureIntegrationRequest $request): ApiResponse
    {
        return $this->configured($request, Integration::TERMINAL);
    }

    /**
     * Turn the organization's integration of the kind on or off, allow it changes or not, choose its acting user and
     * ФОП, as the request asks, and answer it.
     *
     * @param ConfigureIntegrationRequest $request
     * @param string $kind
     *
     * @return ApiResponse
     */
    protected function configured(ConfigureIntegrationRequest $request, string $kind): ApiResponse
    {
        $integration = DB::transaction(function () use ($request, $kind) {
            $integration = $this->integrationOf($request->orgId(), $kind);

            if ($request->has('enabled')) {
                $request->boolean('enabled')
                    ? $this->integrations->enable($integration, $request->user())
                    : $this->integrations->disable($integration, $request->user());
            }

            if ($request->has('writes')) {
                $this->integrations->allowWrites($integration, $request->user(), $request->boolean('writes'));
            }

            $this->integrations->configure($integration, $request->safe()->only(['acting_user_id', 'profile_ids']));
            $integration->save();

            return $integration;
        });

        return $this->asResourceResponse($integration->fresh(['enabledBy', 'disabledBy', 'actingUser', 'writesEnabledBy']))->setMessage('Updated');
    }

    /**
     * Handle the `rekey` operation: a new key, which stops the old one, while it's on.
     *
     * @param IntegrationRequest $request
     *
     * @return ApiResponse
     */
    protected function handleRekey(IntegrationRequest $request): ApiResponse
    {
        $integration = $this->integrationOf($request->orgId());

        if (!$integration->isEnabled()) {
            return $this->turnedOff();
        }

        $this->integrations->rekey($integration);
        $integration->save();

        return $this->asResourceResponse($integration->fresh(['enabledBy', 'disabledBy', 'actingUser', 'writesEnabledBy']))->setMessage('Updated');
    }

    /**
     * Handle the `connection` operation: how Claude starts the server for it, with its key, while it's on.
     *
     * @param IntegrationRequest $request
     *
     * @return ApiResponse
     */
    protected function handleConnection(IntegrationRequest $request): ApiResponse
    {
        $integration = $this->integrationOf($request->orgId());

        return $integration->isEnabled()
            ? ApiResponse::ok(['data' => app(ClaudeConnection::class)->for($integration)])
            : $this->turnedOff();
    }

    /**
     * Handle the `probe` operation: whether Claude Code and Claude Desktop on this computer have its server.
     *
     * @param IntegrationRequest $request
     *
     * @return ApiResponse
     */
    protected function handleProbe(IntegrationRequest $request): ApiResponse
    {
        return ApiResponse::ok(['data' => app(ClaudeProbe::class)->probe($this->integrationOf($request->orgId()))]);
    }

    /**
     * Get the organization's integration of the kind (Claude's, unless another is named), with its users.
     *
     * @param int $organizationId
     * @param string $kind
     *
     * @return Integration
     */
    protected function integrationOf(int $organizationId, string $kind = Integration::CLAUDE): Integration
    {
        return Integration::of($organizationId, $kind)->loadMissing(['enabledBy', 'disabledBy', 'actingUser', 'writesEnabledBy']);
    }

    /**
     * Get the answer to a request, which needs the integration on.
     *
     * @return ApiResponse
     */
    protected function turnedOff(): ApiResponse
    {
        return ApiResponse::make([], 409, __('Turn Claude on in Settings → Integrations first.'));
    }
}
