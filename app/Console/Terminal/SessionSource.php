<?php

namespace PryTax\Console\Terminal;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use PryTax\Models\Payment;
use PryTax\Models\Profile;

/**
 * Class SessionSource.
 *
 * The full-screen app's data, read through the session: as its user, in the ФОП's organization, in a transaction,
 * which is always rolled back (`TerminalSession::read()`); the integration read afresh with each overview and each
 * list of invoices. It writes through the session too: through the app's own API, in-process, only while the
 * integration allows changes (`TerminalSession::apiWrite()`), a ФОП's new invoice (`NewInvoice`), new receipt
 * (`NewReceipt`) and its quarters' taxes paid and declarations filed (`QuarterTaxes`); and it reads an invoice's PDF through the API (`TerminalSession::invoicePdf()`), with or without
 * changes allowed.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class SessionSource implements TerminalFileSource, TerminalSource, TerminalWriter
{
    /**
     * The ФОП the user may see, once read.
     *
     * @var Collection<int, Profile>|null
     */
    protected ?Collection $profiles = null;

    /**
     * SessionSource constructor.
     *
     * @param TerminalSession $session
     */
    public function __construct(protected TerminalSession $session) {}

    /**
     * Get the ФОП, which can be shown: the active first, then by name.
     *
     * @return list<array{id: int, full_name: string, short_name: string, is_active: bool}>
     */
    public function profiles(): array
    {
        return $this->models()->map(fn (Profile $profile) => [
            'id' => $profile->id,
            'full_name' => (string) $profile->full_name,
            'short_name' => (string) $profile->short_name,
            'is_active' => (bool) $profile->is_active,
        ])->values()->all();
    }

    /**
     * Get a ФОП's overview, at the start and on each reload, after reading the integration afresh (a `SessionEnded`
     * once it's turned off meanwhile), with whether the user's role may record a receipt (`can_receive`), which `+`
     * asks, and the role's name (`role`), which the app names where the role refuses a write.
     *
     * @param int $profile
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function overview(int $profile): array
    {
        $this->session->refresh();
        $this->profiles = null;

        return [
            ...$this->session->read($this->model($profile), fn (Profile $model) => [
                ...app(OverviewData::class)->make($model),
                'can_receive' => (bool) Auth::user()?->can('create', Payment::class),
            ]),
            'role' => $this->session->role(),
        ];
    }

    /**
     * Get a ФОП's quarter, with what the user's role may write of its taxes and declaration (`can`), which `p`, `P`,
     * `u` and `D` ask.
     *
     * @param int $profile
     * @param int $year
     * @param int $quarter
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function quarter(int $profile, int $year, int $quarter): array
    {
        return $this->session->read($this->model($profile), fn (Profile $model) => [
            ...app(QuarterData::class)->make($model, $year, $quarter),
            'can' => QuarterTaxes::abilities(),
        ]);
    }

    /**
     * Get a ФОП's invoices, after reading the integration afresh (a `SessionEnded` once it's turned off meanwhile), as
     * a reload of the list does.
     *
     * @param int $profile
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function invoices(int $profile): array
    {
        $this->session->refresh();

        return $this->session->read($this->model($profile), fn (Profile $model) => app(InvoicesData::class)->make($model));
    }

    /**
     * Get a ФОП's invoice.
     *
     * @param int $profile
     * @param int $invoice
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function invoice(int $profile, int $invoice): array
    {
        return $this->session->read($this->model($profile), fn (Profile $model) => app(InvoiceData::class)->make($model, $invoice));
    }

    /**
     * Get an invoice's PDF through the API, after reading the integration afresh (a `SessionEnded` once it's turned off
     * meanwhile); a read, so changes needn't be allowed.
     *
     * @param int $profile
     * @param int $invoice
     *
     * @return ApiAnswer
     * @throws TerminalException
     */
    public function invoicePdf(int $profile, int $invoice): ApiAnswer
    {
        $this->session->refresh();

        return $this->session->invoicePdf($this->model($profile)->id, $invoice);
    }

    /**
     * Determine whether the integration allowed changes when it was last read.
     *
     * @return bool
     */
    public function allowsWrites(): bool
    {
        return $this->session->allowsWrites();
    }

    /**
     * Write through the API, and get its answer (a refusal too).
     *
     * @param string $method
     * @param string $path
     * @param array<string, mixed>|null $body
     *
     * @return ApiAnswer
     * @throws TerminalException
     */
    public function write(string $method, string $path, ?array $body = null): ApiAnswer
    {
        return $this->session->apiWrite($method, $path, $body);
    }

    /**
     * Get the new invoice of a ФОП.
     *
     * @param int $profile
     *
     * @return NewInvoice
     * @throws TerminalException
     */
    public function newInvoice(int $profile): NewInvoice
    {
        return new NewInvoice($this->session, $this->model($profile));
    }

    /**
     * Get the new receipt of a ФОП.
     *
     * @param int $profile
     *
     * @return NewReceipt
     * @throws TerminalException
     */
    public function newReceipt(int $profile): NewReceipt
    {
        return new NewReceipt($this->session, $this->model($profile));
    }

    /**
     * Get the writes of a ФОП's quarters.
     *
     * @param int $profile
     *
     * @return QuarterTaxes
     * @throws TerminalException
     */
    public function taxes(int $profile): QuarterTaxes
    {
        return new QuarterTaxes($this->session, $this->model($profile));
    }

    /**
     * Get the ФОП the user may see.
     *
     * @return Collection<int, Profile>
     */
    protected function models(): Collection
    {
        return $this->profiles ??= $this->session->profiles();
    }

    /**
     * Get the ФОП of the id, as the session finds it.
     *
     * @param int $id
     *
     * @return Profile
     * @throws TerminalException
     */
    protected function model(int $id): Profile
    {
        return $this->models()->firstWhere('id', $id) ?? $this->session->profile((string) $id);
    }
}
