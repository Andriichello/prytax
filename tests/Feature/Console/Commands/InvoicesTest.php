<?php

namespace Tests\Feature\Console\Commands;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PryTax\Models\Profile;
use PryTax\Services\Invoices\InvoiceWriter;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class InvoicesTest.
 *
 * `prytax:invoices`: the invoices as JSON on one line, equal to `InvoicesData`, and as a plain aligned table in the
 * user's language (or `--locale`), without escape codes, by year, a draft with the number its freeze would give;
 * narrowed by `--status` (`unpaid` for ready and sent) and `--year`; a status or a year, which isn't one, refused; only
 * through the terminal's integration, the run recorded.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class InvoicesTest extends TestCase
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
     * The e-mail of its owner, whom the terminal acts as.
     *
     * @var string
     */
    private string $email;

    /**
     * Set up the test: a ФОП with a frozen invoice for September 2026 and a draft for November, on 5 December 2026.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $user = $this->userOf($this->profile->organization);
        $user->forceFill(['locale' => 'uk'])->save();
        $this->email = $user->email;
        $this->turnTerminalOn($user);
        $account = $this->createAccount($this->profile);
        $frozen = $this->createFrozenInvoice($this->profile, $account);
        $this->inProfile($this->profile, fn () => app(InvoiceWriter::class)->create($this->profile, [
            'client_id' => $frozen->client_id,
            'contract_id' => $frozen->contract_id,
            'receiving_account_id' => $account->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'items' => [['quantity' => '10']],
        ]));
    }

    /**
     * Test that `--json` prints the invoices on one line, newest first, with the counts per filter, and the run is
     * recorded on the integration.
     *
     * @return void
     */
    public function testPrintsTheInvoicesAsJson(): void
    {
        $this->assertSame(0, Artisan::call('prytax:invoices', ['--json' => true]));
        $output = Artisan::output();
        $data = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, substr_count(trim($output), "\n") + 1);
        $this->assertSame($this->profile->id, $data['profile']['id']);
        $this->assertSame(['all' => 2, 'unpaid' => 1, 'drafts' => 1], $data['counts']);
        $this->assertSame(['draft', 'ready'], array_column($data['years'][0]['invoices'], 'status'));
        $this->assertSame('3892.50', $data['years'][0]['invoices'][1]['total']);
        $this->assertSame('prytax:invoices', DB::table('integrations')->value('last_tool'));
    }

    /**
     * Test that the table names the ФОП and each invoice with its number, client, total, status and due date, a
     * draft's number as its preview, in the user's language or the one asked for, without escape codes.
     *
     * @return void
     */
    public function testPrintsTheInvoicesAsAPlainTable(): void
    {
        Artisan::call('prytax:invoices', ['--user' => $this->email, '--no-interaction' => true]);
        $ukrainian = str_replace("\u{202F}", ' ', Artisan::output());
        Artisan::call('prytax:invoices', ['--locale' => 'en', '--no-interaction' => true]);
        $english = str_replace("\u{202F}", ' ', Artisan::output());

        $this->assertStringStartsWith('PryTax · Коваленко О. П. · ФОП 3 група · дані на 05.12.2026 10:00', $ukrainian);
        $this->assertMatchesRegularExpression('/^Номер\s+Клієнт\s+Період\s+Дата\s+Сума\s+Валюта\s+Статус\s+Сплатити до\s+Отримано\s+Залишок$/mu', $ukrainian);
        $this->assertMatchesRegularExpression('/^2026$/mu', $ukrainian);
        // A draft's preview number stands as it is in the table, its status beside it
        $this->assertMatchesRegularExpression('/^  \S+-2026-11-30-\d+\s+Brightline Labs LLC\s+11\.2026\s+30\.11\.2026\s+450\.00\s+USD\s+чернетка/mu', $ukrainian);
        $this->assertStringNotContainsString('наступний номер', $ukrainian);
        $this->assertMatchesRegularExpression('/^  \S+\s+Brightline Labs LLC\s+09\.2026\s+30\.09\.2026\s+3 892\.50\s+USD\s+прострочено з 14\.10\.2026\s+14\.10\.2026\s+0\.00\s+3 892\.50$/mu', $ukrainian);
        $this->assertMatchesRegularExpression('/^  \S+\s+Brightline Labs LLC\s+2026-09\s+2026-09-30\s+3 892\.50\s+USD\s+overdue since 2026-10-14/mu', $english);
        $this->assertStringNotContainsString("\e", $ukrainian . $english);
    }

    /**
     * Test that `--status` and `--year` narrow the list, and that a status or a year, which isn't one, is refused
     * with what there is.
     *
     * @return void
     */
    public function testNarrowsByStatusAndYear(): void
    {
        $statuses = function (array $options): array {
            Artisan::call('prytax:invoices', ['--json' => true, ...$options]);

            return array_column(array_merge(...array_column(json_decode(Artisan::output(), true)['years'], 'invoices')), 'status');
        };

        $this->assertSame(['ready'], $statuses(['--status' => 'unpaid']));
        $this->assertSame(['draft', 'ready'], $statuses(['--status' => 'ready, draft']));
        $this->assertSame([], $statuses(['--year' => '2025']));

        Artisan::call('prytax:invoices', ['--year' => '2025', '--locale' => 'en', '--no-interaction' => true]);
        $this->assertStringContainsString('No invoices.', Artisan::output());

        // A year without invoices, however long ago, lists none: only what isn't a year is refused
        $this->assertSame(0, Artisan::call('prytax:invoices', ['--year' => '1999', '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('No invoices.', Artisan::output());
        $this->assertSame([], $statuses(['--year' => '2101']));

        $this->assertSame(1, Artisan::call('prytax:invoices', ['--status' => 'overdue', '--locale' => 'en']));
        $this->assertStringContainsString('There\'s no status "overdue"', Artisan::output());
        $this->assertSame(1, Artisan::call('prytax:invoices', ['--year' => '26', '--locale' => 'en']));
        $this->assertStringContainsString('"26" isn\'t a year', Artisan::output());
    }
}
