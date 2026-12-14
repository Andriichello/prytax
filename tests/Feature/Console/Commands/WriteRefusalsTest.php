<?php

namespace Tests\Feature\Console\Commands;

use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PryTax\Models\Account;
use PryTax\Models\Invoice;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class WriteRefusalsTest.
 *
 * The refusals of the terminal's write commands that came first (fix 1a, items 6 and 7): a role that may not write is
 * refused before anything is read or shown, with the terminal's own message naming the role, never the API's English
 * line; and an error raised before the session is open is said in `--locale` when it is valid, else in the language of
 * the integration's acting user, else the app's.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class WriteRefusalsTest extends TestCase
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
     * Its owner, who turned the terminal on.
     *
     * @var User
     */
    private User $owner;

    /**
     * A frozen invoice, with something left to pay.
     *
     * @var Invoice
     */
    private Invoice $invoice;

    /**
     * Set up the test: on 5 December 2026, a ФОП with an account, a frozen invoice and a receipt in III кв. 2026; its
     * owner and a viewer, both in Ukrainian.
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
        $account = $this->createAccount($this->profile);
        $this->invoice = $this->createFrozenInvoice($this->profile, $account);
        $this->inProfile($this->profile, fn () => Payment::factory()->create(['profile_id' => $this->profile->id, 'received_at' => '2026-08-12']));
    }

    /**
     * Test that each write command refuses a viewer as the acting user at once, naming the role in the terminal's own
     * words, before any summary is printed or the API is asked; nothing is written.
     *
     * @return void
     */
    public function testRefusesARoleThatMayNotWriteBeforeAnything(): void
    {
        $viewer = $this->userOf($this->profile->organization, 'viewer');
        $viewer->forceFill(['locale' => 'uk'])->save();
        $this->turnTerminalOn($this->owner, writes: true, actor: $viewer);
        $before = $this->rows();

        foreach ([
            ['prytax:receipt:add', ['--invoice' => $this->invoice->number], 'записувати надходження'],
            ['prytax:invoice:new', ['--hours' => '10'], 'створювати інвойси'],
            ['prytax:tax:pay', ['period' => '2026Q3'], 'записувати сплату податків'],
            ['prytax:declaration:filed', ['period' => '2026Q3'], 'змінювати декларацію'],
        ] as [$command, $options, $what]) {
            $code = Artisan::call($command, [...$options, '--yes' => true, '--no-interaction' => true]);
            $output = Artisan::output();

            $this->assertSame(1, $code, $command);
            $this->assertSame("Роль користувача термінала (перегляд) не дозволяє $what.", trim($output), $command);
            $this->assertStringNotContainsString('This action is unauthorized', $output);
        }

        $this->assertSame($before, $this->rows());
    }

    /**
     * Test that an error raised before the session is open is said in the acting user's language (here Ukrainian, the
     * app's being English): another user named, a language the app hasn't, the terminal turned off (who turned it off);
     * in `--locale` where it is valid; and in the app's language where no user's is known.
     *
     * @return void
     */
    public function testSaysAnEarlyRefusalInTheActingUsersLanguage(): void
    {
        config(['app.locale' => 'en']);
        $this->turnTerminalOn($this->owner);

        $this->assertSame(1, Artisan::call('prytax:invoices', ['--user' => 'maria@example.com', '--no-interaction' => true]));
        $this->assertStringContainsString('Термінал працює від імені ' . $this->owner->email, Artisan::output());

        $this->assertSame(1, Artisan::call('prytax:invoices', ['--locale' => 'xx', '--no-interaction' => true]));
        $this->assertStringContainsString('Немає мови «xx»', Artisan::output());

        $this->assertSame(1, Artisan::call('prytax:invoices', ['--user' => 'maria@example.com', '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('The terminal acts as ' . $this->owner->email, Artisan::output());

        // Turned off: in the language of who turned it off; with no terminal at all, no user's is known: the app's
        DB::table('integrations')->update(['enabled_at' => null, 'enabled_by_user_id' => null, 'disabled_at' => now(), 'disabled_by_user_id' => $this->owner->id]);
        $this->assertSame(1, Artisan::call('prytax:invoices', ['--no-interaction' => true]));
        $this->assertStringContainsString('Термінал вимкнено', Artisan::output());

        // Turned off with only the user who turned it on known (no one chosen, no one recorded turning it off): theirs
        config(['app.locale' => 'en']);
        DB::table('integrations')->update(['acting_user_id' => null, 'enabled_by_user_id' => $this->owner->id, 'disabled_by_user_id' => null]);
        $this->assertSame(1, Artisan::call('prytax:invoices', ['--no-interaction' => true]));
        $this->assertStringContainsString('Термінал вимкнено', Artisan::output());

        // Setting a language sets `app.locale`: the app's English again
        config(['app.locale' => 'en']);
        DB::table('integrations')->delete();
        $this->assertSame(1, Artisan::call('prytax:invoices', ['--no-interaction' => true]));
        $this->assertStringContainsString('The terminal is turned off', Artisan::output());

        config(['app.locale' => 'uk']);
        $this->assertSame(1, Artisan::call('prytax:invoices', ['--no-interaction' => true]));
        $this->assertStringContainsString('Термінал вимкнено', Artisan::output());
    }

    /**
     * Get the rows the writes would change.
     *
     * @return array<string, int>
     */
    private function rows(): array
    {
        return collect(['invoices', 'payments', 'tax_payments', 'tax_periods'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all()
            + ['locked' => DB::table('tax_periods')->whereNotNull('locked_at')->count(), 'accounts' => Account::query()->withoutGlobalScopes()->count()];
    }
}
