<?php

namespace Tests\Feature\Console\Commands;

use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PryTax\Enums\TaxPaymentStatus;
use PryTax\Models\Account;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use PryTax\Services\Taxes\TaxPaymentRecorder;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TaxPayTest.
 *
 * `prytax:tax:pay`: without a terminal and without `--yes` it prints the quarter's unpaid lines, their sums per tax,
 * the account and the date, and writes nothing (exit 1, saying so); with it each unpaid line lands paid as the web
 * app's form records it (from the primary account taxes are paid from, today), sent and failed payments left as they
 * are; `--tax`, `--date` and `--account` narrow and change it; `--json` prints the payments on one line; the first
 * refusal stops it, saying how many were recorded; a quarter without unpaid lines succeeds writing nothing; a tax, a
 * date or an account which isn't one, several accounts and none named, one in a foreign currency, and changes not
 * allowed are refused, nothing written.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class TaxPayTest extends TestCase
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
     * Its owner, whom the terminal acts as.
     *
     * @var User
     */
    private User $owner;

    /**
     * Its UAH account, the primary one taxes are paid from.
     *
     * @var Account
     */
    private Account $account;

    /**
     * Its receipt of III кв. 2026 (ЄП 2 050.00, ВЗ 410.00).
     *
     * @var Payment
     */
    private Payment $receipt;

    /**
     * Set up the test: on 5 December 2026, in Ukrainian, a ФОП with a receipt in III кв. 2026 (so five unpaid lines: ЄСВ
     * of July, August and September, the receipt's ЄП and ВЗ), a primary UAH account taxes are paid from, the terminal
     * on with changes allowed.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->owner->forceFill(['locale' => 'uk'])->save();
        $this->account = $this->createAccount($this->profile, ['name' => 'ПриватБанк ФОП', 'kind' => 'fop_bank', 'currency' => 'UAH']);
        $this->inProfile($this->profile, fn () => $this->profile->updateSettings(['taxes.payment_account_ids' => [$this->account->id], 'taxes.default_account_id' => $this->account->id]));
        $this->receipt = $this->inProfile($this->profile, fn () => Payment::factory()->create(['profile_id' => $this->profile->id, 'received_at' => '2026-08-12']));
        $this->turnTerminalOn($this->owner, writes: true);
    }

    /**
     * Test that without a terminal and without `--yes` the lines, the sums, the account and the date are printed,
     * nothing is written, and the command fails saying so.
     *
     * @return void
     */
    public function testPrintsTheSummaryAndWritesNothingWithoutYes(): void
    {
        $code = Artisan::call('prytax:tax:pay', ['period' => '2026Q3', '--no-interaction' => true]);
        $output = str_replace("\u{202F}", ' ', Artisan::output());

        $this->assertSame(1, $code);
        $this->assertStringContainsString('сплата податків · III кв. 2026', $output);
        $this->assertMatchesRegularExpression('/ЄП\s+12\.08\.2026\s+\S.*2 050\.00\s+до 19\.11\.2026/u', $output);
        $this->assertMatchesRegularExpression('/ЄСВ\s+за липень\s+[\d ]+\.\d\d\s+до /u', $output);
        $this->assertMatchesRegularExpression('/Разом\s+ЄП 2 050\.00, ВЗ 410\.00, ЄСВ [\d ]+\.\d\d · Рядки: 5/u', $output);
        $this->assertMatchesRegularExpression('/Рахунок\s+ПриватБанк ФОП · UAH/u', $output);
        $this->assertMatchesRegularExpression('/Дата сплати\s+05\.12\.2026/u', $output);
        $this->assertStringContainsString(trans('terminal.errors.needs_yes', [], 'uk'), $output);
        $this->assertSame(0, TaxPayment::query()->withoutGlobalScopes()->count());
    }

    /**
     * Test that with `--yes` every unpaid line lands paid as the web app's form records each (the receipt's ЄП, a
     * month's ЄСВ with what it owes), from the primary account, today; a sent payment is left as it is, and said, before
     * (how many, their sums, confirmed each with `p`) and after (still to pay for the quarter, as its declaration says).
     *
     * @return void
     */
    public function testRecordsEveryUnpaidLineAsTheWebAppDoes(): void
    {
        $sent = $this->record(['tax_type' => 'military_levy', 'allocation' => 'payment', 'payment_id' => $this->receipt->id, 'status' => 'sent', 'paid_at' => '2026-11-18']);

        $code = Artisan::call('prytax:tax:pay', ['period' => '2026Q3', '--yes' => true, '--no-interaction' => true]);

        $output = str_replace("\u{202F}", ' ', Artisan::output());
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Надіслані платежі не входять (1: ВЗ 410.00): кожен підтверджують клавішею p на його рядку', $output);
        $this->assertStringContainsString('Сплачено рядків: 4', $output);
        // What is still to pay is the declaration's, read after the write (the sent ВЗ isn't paid yet)
        $toPay = json_decode($this->declarationJson(), true, flags: JSON_THROW_ON_ERROR)['to_pay'];
        $this->assertStringContainsString('До сплати за III кв. 2026 лишається ' . number_format((float) $toPay, 2, '.', ' ') . ' (', $output);
        $this->assertMatchesRegularExpression('/лишається [\d ]+\.\d\d \(.*ВЗ [\d ]+\.\d\d.*\)\.$/mu', $output);
        $paid = TaxPayment::query()->withoutGlobalScopes()->where('status', 'paid')->orderBy('id')->get();
        $this->assertSame(['social_contribution', 'social_contribution', 'single_tax', 'social_contribution'], $paid->map(fn (TaxPayment $payment) => $payment->tax_type->value)->all());
        $this->assertSame([7, 8, 8, 9], $paid->pluck('period_month')->map(fn ($month) => $month === null ? null : (int) $month)->all());
        $this->assertSame([$this->account->id], $paid->pluck('paid_from_account_id')->unique()->values()->all());
        $this->assertSame(['2026-12-05'], $paid->map(fn (TaxPayment $payment) => $payment->paid_at->toDateString())->unique()->values()->all());
        $this->assertSame('2050.00', $paid[2]->amount);
        $this->assertSame(TaxPaymentStatus::Sent, $sent->refresh()->status);

        // The web app's own payment of a month's ЄСВ is the same row
        $row = fn (TaxPayment $payment) => Arr::except((array) DB::table('tax_payments')->find($payment->id), ['id', 'created_at', 'updated_at']);
        $mine = $row($paid[0]);
        DB::table('tax_payments')->where('id', $paid[0]->id)->delete();
        $this->actingAs($this->owner);
        $this->postJson($this->profilePath($this->profile, 'tax-payments'), [
            'tax_type' => 'social_contribution', 'period_year' => 2026, 'period_month' => 7, 'amount' => $paid[0]->amount, 'status' => 'paid',
            'paid_at' => '2026-12-05', 'paid_from_account_id' => $this->account->id, 'original_amount' => null, 'reference' => null,
        ])->assertCreated();
        $this->assertSame($mine, $row(TaxPayment::query()->withoutGlobalScopes()->latest('id')->first()));
    }

    /**
     * Test that `--tax`, `--date` and `--account` narrow the lines and change the date and account, and that `--json`
     * prints on one line the payments recorded, what was left out and what is still to pay.
     *
     * @return void
     */
    public function testNarrowsByItsOptionsAndPrintsJson(): void
    {
        $other = $this->createAccount($this->profile, ['name' => 'Monobank ФОП', 'kind' => 'fop_bank', 'currency' => 'UAH']);
        $this->inProfile($this->profile, fn () => $this->profile->updateSettings(['taxes.payment_account_ids' => [$this->account->id, $other->id]]));

        $this->record(['tax_type' => 'social_contribution', 'allocation' => 'month', 'period_year' => 2026, 'period_month' => 7, 'amount' => '100.00', 'status' => 'sent', 'paid_at' => '2026-11-18']);

        $code = Artisan::call('prytax:tax:pay', ['period' => '2026q3', '--tax' => 'ЄП,vz', '--date' => '01.12.2026', '--account' => 'mono', '--yes' => true, '--json' => true]);
        $output = trim(Artisan::output());

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString("\n", $output);
        $json = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['recorded', 'left_out', 'to_pay', 'refused'], array_keys($json));
        // The sent ЄСВ isn't of the taxes asked: nothing of them is left out
        $this->assertSame(['sent' => ['count' => 0, 'totals' => []]], $json['left_out']);
        $this->assertSame(json_decode((string) $this->declarationJson(), true)['to_pay'], $json['to_pay']['total']);
        $this->assertNull($json['refused']);
        $data = $json['recorded'];
        $this->assertSame(['single_tax', 'military_levy'], array_column($data, 'tax_type'));
        $this->assertSame([$other->id, $other->id], array_column($data, 'paid_from_account_id'));
        $this->assertSame(['2026-12-01', '2026-12-01'], array_map(fn (string $date) => substr($date, 0, 10), array_column($data, 'paid_at')));
        $this->assertSame(3, TaxPayment::query()->withoutGlobalScopes()->count());
    }

    /**
     * Test that the first refusal stops it, saying how many were recorded and which line was refused with the API's
     * message; and that a quarter without unpaid lines then succeeds, writing nothing.
     *
     * @return void
     */
    public function testStopsAtTheFirstRefusalAndThenHasNothingToPay(): void
    {
        // The API refuses the second line (a refusal of its own, as a model's validation would)
        $calls = 0;
        TaxPayment::creating(function () use (&$calls) {
            if (++$calls === 2) {
                throw ValidationException::withMessages(['amount' => ['Відмова API.']]);
            }
        });
        $code = Artisan::call('prytax:tax:pay', ['period' => '2026Q3', '--yes' => true, '--no-interaction' => true]);
        $output = str_replace("\u{202F}", ' ', Artisan::output());

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/Сплачено 1 з 5; не сплачено ЄСВ .*: Відмова API\. До сплати за III кв\. 2026 лишається /u', $output);
        $this->assertSame(1, TaxPayment::query()->withoutGlobalScopes()->count());

        $this->assertSame(0, Artisan::call('prytax:tax:pay', ['period' => '2026Q3', '--yes' => true, '--no-interaction' => true]));
        $this->assertSame(0, Artisan::call('prytax:tax:pay', ['period' => '2026Q3', '--yes' => true, '--no-interaction' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('Несплачених рядків за III кв. 2026 немає.', $output);
        $this->assertMatchesRegularExpression('/^(За III кв\. 2026 сплачувати більше нічого\.|До сплати за III кв\. 2026 лишається .+)$/mu', $output);
        $this->assertSame(5, TaxPayment::query()->withoutGlobalScopes()->count());
    }

    /**
     * Test that a tax, a date or an account which isn't one, several accounts and none named nor primary, one in a
     * foreign currency, and changes not allowed are refused, nothing written.
     *
     * @return void
     */
    public function testRefusesWhatItCantWrite(): void
    {
        $refused = function (array $options, string $message) {
            $code = Artisan::call('prytax:tax:pay', ['period' => '2026Q3', '--yes' => true, '--no-interaction' => true, ...$options]);

            $this->assertSame(1, $code);
            $this->assertStringContainsString($message, Artisan::output());
        };

        $refused(['--tax' => 'pdv'], '«pdv» — не податок');
        $refused(['--date' => '32.13.2026'], '«32.13.2026» — не дата');
        // A date after today is refused before anything is sent (the API would refuse it at the first line)
        $refused(['--date' => '2026-12-06'], '«2026-12-06» — пізніше за сьогодні, 05.12.2026');
        $refused(['--account' => 'nothing'], 'Жоден рахунок сплати податків не зветься «nothing»');

        $usd = $this->createAccount($this->profile, ['name' => 'Monobank ФОП USD', 'kind' => 'fop_bank', 'currency' => 'USD']);
        $this->inProfile($this->profile, fn () => $this->profile->updateSettings(['taxes.payment_account_ids' => [$this->account->id, $usd->id], 'taxes.default_account_id' => null]));
        $refused([], 'Укажіть рахунок сплати податків: --account=');
        $refused(['--account' => 'usd'], 'Рахунок Monobank ФОП USD у USD: сплату з нього');

        DB::table('integrations')->update(['writes_enabled_at' => null]);
        $refused([], trans('terminal.errors.read_only', [], 'uk'));
        $this->assertSame(0, TaxPayment::query()->withoutGlobalScopes()->count());
    }

    /**
     * Get `prytax:declaration --json` of III кв. 2026.
     *
     * @return string
     */
    private function declarationJson(): string
    {
        Artisan::call('prytax:declaration', ['period' => '2026Q3', '--json' => true]);

        return trim(Artisan::output());
    }

    /**
     * Record a tax payment of the ФОП through the recorder, as the web app's API would.
     *
     * @param array<string, mixed> $data
     *
     * @return TaxPayment
     */
    private function record(array $data): TaxPayment
    {
        return $this->inProfile($this->profile, fn () => app(TaxPaymentRecorder::class)->record($this->profile, $data));
    }
}
