<?php

namespace Tests\Feature\Console\Terminal;

use Carbon\CarbonImmutable;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PryTax\Console\Terminal\InvoiceData;
use PryTax\Console\Terminal\InvoicesData;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Account;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Invoices\InvoiceLifecycle;
use PryTax\Services\Invoices\InvoiceWriter;
use PryTax\Services\Payments\PaymentRecorder;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class InvoicesDataTest.
 *
 * The terminal's invoices (`InvoicesData`, `InvoiceData`): the list's invoices, order, numbers, totals, what was
 * received and its counts per filter equal the API's list and facets; a draft shows the number its freeze would give;
 * an open invoice past its due date is overdue since it (as the overview names a missed deadline), until it is
 * covered; the virtual records of payments without an invoice are left out; an invoice's items and receipts equal the
 * API's page; the actions follow its status and the user's role; nothing is kept after the read.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class InvoicesDataTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * The ФОП.
     *
     * @var Profile
     */
    private Profile $profile;

    /**
     * Its account.
     *
     * @var Account
     */
    private Account $account;

    /**
     * Set up the test: a ФОП on 5 December 2026, its PDFs stored nowhere.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile();
        $this->account = $this->createAccount($this->profile);
        $this->cacheRates(['USD' => ['2026-10-05' => '41.2000', '2026-11-10' => '41.5000']]);
    }

    /**
     * Test that the list's invoices, their order, numbers, totals, received amounts and due dates are the API's, and
     * its counts per filter are the facets'; the record of a payment without an invoice is left out.
     *
     * @return void
     */
    public function testListsTheInvoicesAsTheApiDoes(): void
    {
        [$paid, $open, $draft] = $this->invoices();
        $owner = $this->userOf($this->profile->organization);

        $list = $this->listOf($owner);
        $invoices = InvoicesData::shown($list, 'all');

        $this->actingAs($owner);
        $api = $this->getJson($this->profilePath($this->profile, 'invoices?filter[status][in]=draft,ready,sent,paid,cancelled&append=number_preview'))->assertOk()->json('data');
        $facets = collect($this->getJson($this->profilePath($this->profile, 'invoices/facets'))->assertOk()->json('data.statuses'))->pluck('count', 'status');

        $this->assertSame(array_column($api, 'id'), array_column($invoices, 'id'));
        $this->assertSame(array_column($api, 'total'), array_column($invoices, 'total'));
        $this->assertSame(array_column($api, 'paid_amount'), array_column($invoices, 'received'));
        $this->assertSame(array_column($api, 'due_at'), array_column($invoices, 'due_at'));
        $this->assertSame(array_column($api, 'currency'), array_column($invoices, 'currency'));
        $this->assertSame(['all' => $facets->sum(), 'unpaid' => $facets['ready'] + ($facets['sent'] ?? 0), 'drafts' => $facets['draft']], $list['counts']);
        $this->assertSame([2026], array_column($list['years'], 'year'));
        $this->assertSame([$draft->id], array_column(InvoicesData::shown($list, 'drafts'), 'id'));
        $this->assertSame([$open->id], array_column(InvoicesData::shown($list, 'unpaid'), 'id'));

        $byId = collect($invoices)->keyBy('id');
        $apiDraft = collect($api)->firstWhere('id', $draft->id);
        $this->assertSame([$apiDraft['number_preview'], true], [$byId[$draft->id]['number'], $byId[$draft->id]['is_preview']]);
        $this->assertSame([$open->number, false], [$byId[$open->id]['number'], $byId[$open->id]['is_preview']]);
        $this->assertSame('Brightline Labs LLC', $byId[$open->id]['client']['name']);
        $this->assertSame([['description' => 'IT services in accordance with the Service Agreement dated April 13, 2023', 'quantity' => '86.50', 'unit' => 'hour', 'unit_price' => '45.00', 'amount' => '3892.50']], $byId[$open->id]['items']);
        $this->assertSame($open->fresh()->primaryFile->name, $byId[$open->id]['file_name']);
        $this->assertTrue($byId[$open->id]['has_file']);
        $this->assertFalse($byId[$draft->id]['has_file']);
        // A draft has no file
        $this->assertNull($byId[$draft->id]['file_name']);

        // Paid in part, past its due date: overdue since it, with what is left; a paid one owes nothing
        $this->assertSame('1000.00', $byId[$open->id]['received']);
        $this->assertSame('2892.50', $byId[$open->id]['outstanding']);
        $this->assertSame(CarbonImmutable::parse($open->due_at)->toDateString(), $byId[$open->id]['overdue_since']);
        $this->assertNull($byId[$paid->id]['outstanding']);
        $this->assertNull($byId[$paid->id]['overdue_since']);
        $this->assertNull($byId[$draft->id]['outstanding']);
    }

    /**
     * Test that the statuses and the year narrow the list, its counts staying those of the year.
     *
     * @return void
     */
    public function testNarrowsTheListByStatusAndYear(): void
    {
        [, $open] = $this->invoices();
        $owner = $this->userOf($this->profile->organization);
        $session = $this->terminalSession($owner);

        $unpaid = $session->read($this->profile, fn (Profile $profile) => app(InvoicesData::class)->make($profile, ['ready', 'sent']));
        $earlier = $session->read($this->profile, fn (Profile $profile) => app(InvoicesData::class)->make($profile, null, 2025));

        $this->assertSame([$open->id], array_column(InvoicesData::shown($unpaid, 'all'), 'id'));
        $this->assertSame(3, $unpaid['counts']['all']);
        $this->assertSame([], $earlier['years']);
        $this->assertSame(['all' => 0, 'unpaid' => 0, 'drafts' => 0], $earlier['counts']);
    }

    /**
     * Test that an invoice's items, totals and receipts are the API's page's, with the account it is paid to, and
     * that nothing is kept after the read.
     *
     * @return void
     */
    public function testReadsAnInvoiceAsItsPageDoes(): void
    {
        [, $open] = $this->invoices();
        $owner = $this->userOf($this->profile->organization);
        $session = $this->terminalSession($owner);
        $counts = fn () => collect(['invoices', 'payments', 'audit_logs', 'tax_periods'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
        $before = $counts();

        $invoice = $session->read($this->profile, fn (Profile $profile) => app(InvoiceData::class)->make($profile, $open->id));

        $this->assertSame($before, $counts());
        $this->actingAs($owner);
        $api = $this->getJson($this->profilePath($this->profile, "invoices/$open->id?include=items,payments,receivingAccount"))->assertOk()->json('data');

        $this->assertSame($api['number'], $invoice['number']);
        $this->assertSame($api['total'], $invoice['total']);
        $this->assertSame($api['paid_amount'], $invoice['received']);
        $this->assertSame(array_column($api['items'], 'amount'), array_column($invoice['items'], 'amount'));
        $this->assertSame(['id' => $this->account->id, 'name' => $api['receivingAccount']['name']], $invoice['account']);
        $this->assertSame([[
            'kind' => 'receipt',
            'date' => '2026-11-10',
            'amount' => $api['payments'][0]['amount'],
            'currency' => 'USD',
            'nbu_rate' => $api['payments'][0]['nbu_rate'],
            'uah_amount' => $api['payments'][0]['uah_amount'],
        ]], $invoice['receipts']);
        $this->assertFalse($invoice['can_unfreeze']);
        // Money of its receipts is kept: the API refuses to cancel it, so cancel isn't offered
        $this->assertSame(['send', 'receipt', 'pdf'], $invoice['actions']);
        $this->actingAs($owner)->postJson($this->profilePath($this->profile, "invoices/$open->id/cancel"))->assertStatus(409);
    }

    /**
     * Test that the actions follow the status and the user's role: a draft is frozen or deleted, a ready one without
     * receipts returns to its draft, a viewer may do nothing; and an invoice of another ФОП isn't found.
     *
     * @return void
     */
    public function testOffersTheActionsTheStatusAndRoleAllow(): void
    {
        [$paid, , $draft] = $this->invoices();
        $ready = $this->createFrozenInvoice($this->profile, $this->account, ['period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $owner = $this->userOf($this->profile->organization);
        $viewer = $this->userOf($this->profile->organization, 'viewer');
        $integration = $this->turnTerminalOn($owner);
        $actions = fn (User $user, Invoice $invoice) => (new TerminalSession($user, $integration))->read($this->profile, fn (Profile $profile) => app(InvoiceData::class)->make($profile, $invoice->id))['actions'];

        $this->assertSame(['freeze', 'delete'], $actions($owner, $draft));
        $this->assertSame(['unfreeze', 'send', 'receipt', 'pdf', 'cancel'], $actions($owner, $ready));
        $this->assertSame(['pdf'], $actions($owner, $paid));
        $this->assertSame(['pdf'], $actions($viewer, $ready));

        // What the status allows whatever the role, so that a key the role refuses says so
        $statusActions = fn (User $user, Invoice $invoice) => (new TerminalSession($user, $integration))->read($this->profile, fn (Profile $profile) => app(InvoiceData::class)->make($profile, $invoice->id))['status_actions'];
        $this->assertSame(['unfreeze', 'send', 'receipt', 'cancel'], array_values(array_intersect(InvoiceData::ACTIONS, $statusActions($viewer, $ready))));
        $this->assertSame(['freeze', 'delete'], array_values(array_intersect(InvoiceData::ACTIONS, $statusActions($viewer, $draft))));

        $other = $this->createProfile($this->profile->organization);
        $this->expectException(TerminalException::class);
        (new TerminalSession($owner, $integration))->read($other, fn (Profile $profile) => app(InvoiceData::class)->make($profile, $ready->id));
    }

    /**
     * Make the ФОП's invoices: one paid in full (September), one paid in part past its due date (October), a draft
     * (November), and a payment without an invoice.
     *
     * @return array{0: Invoice, 1: Invoice, 2: Invoice}
     */
    private function invoices(): array
    {
        $paid = $this->createFrozenInvoice($this->profile, $this->account);
        $this->recordReceipt($this->profile, $paid, $this->account);
        $this->inProfile($this->profile, fn () => app(InvoiceLifecycle::class)->pay($this->profile, $paid->fresh(), '2026-10-05'));
        $open = $this->createFrozenInvoice($this->profile, $this->account, ['period_start' => '2026-10-01', 'period_end' => '2026-10-31']);
        $this->recordReceipt($this->profile, $open, $this->account, ['amount' => '1000.00', 'received_at' => '2026-11-10']);
        [$client, $contract] = $this->createClientWithContract($this->profile, ['name' => 'Kestrel Studio', 'abbreviation' => 'KS']);
        $draft = $this->inProfile($this->profile, fn () => app(InvoiceWriter::class)->create($this->profile, [
            'client_id' => $client->id,
            'contract_id' => $contract->id,
            'receiving_account_id' => $this->account->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'items' => [['quantity' => '10']],
        ]));
        $this->inProfile($this->profile, fn () => app(PaymentRecorder::class)->record($this->profile, [
            'virtual_invoice' => ['client_id' => $client->id, 'contract_id' => $contract->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            'amount' => '500.00',
            'received_to_account_id' => $this->account->id,
            'received_at' => '2026-10-05',
        ]));

        return [$paid->fresh(), $open->fresh(), $draft->fresh()];
    }

    /**
     * Read the ФОП's whole list as the user.
     *
     * @param User $user
     *
     * @return array<string, mixed>
     */
    private function listOf(User $user): array
    {
        return $this->terminalSession($user)->read($this->profile, fn (Profile $profile) => app(InvoicesData::class)->make($profile));
    }
}
