<?php

namespace Tests\Feature;

use App\Mail\NotificationMail;
use App\Models\Client;
use App\Models\InstallmentPlan;
use App\Models\Invoice;
use App\Models\NotificationLog;
use App\Models\Property;
use App\Services\InvoiceScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Scheduled emails (php artisan invoicify:send-notifications):
 *  - Due-soon reminder: an unpaid invoice due today up to 3 days ahead, sent once.
 *  - Overdue notice: an unpaid invoice whose due date is before today; first notice,
 *    then repeated every 7 days.
 *  - Paid invoices and archived clients never get an email; the daily limit is respected.
 * Every test pins "today" so the day-by-day boundaries are exact.
 */
class NotificationScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'invoicify.reminder_days_before' => 3,
            'invoicify.overdue_repeat_days' => 7,
            'invoicify.daily_email_limit' => 0,
            'invoicify.late_fee_percent' => 0, // keep amounts simple: only the email rules are under test
        ]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 3 installments of 1,000 due 2027-02-01, 2027-03-01 and 2027-04-01. */
    private function makeClient(): Client
    {
        $client = Client::create(['name' => 'Test Client', 'email' => uniqid().'@example.com']);
        $property = Property::create(['client_id' => $client->id, 'name' => 'Lot 1', 'type' => 'Open Lot', 'total_price' => 3000]);
        $plan = InstallmentPlan::create([
            'client_id' => $client->id, 'property_id' => $property->id,
            'monthly_amount' => 1000, 'term_months' => 3, 'first_due_date' => '2027-02-01',
        ]);
        app(InvoiceScheduleService::class)->generate($plan);

        return $client;
    }

    private function first(Client $client): Invoice
    {
        return Invoice::where('client_id', $client->id)->orderBy('sequence')->first();
    }

    private function runCommand(): void
    {
        $this->artisan('invoicify:send-notifications')->assertExitCode(0);
    }

    private function logsOfType(string $type): int
    {
        return NotificationLog::where('type', $type)->where('status', 'Sent')->count();
    }

    public function test_reminder_is_sent_exactly_three_days_before_the_due_date(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-01-29'); // due 02-01 minus 3 days

        $this->runCommand();

        $this->assertSame(1, $this->logsOfType('Due Soon Reminder'));
        $this->assertNotNull($this->first($client)->fresh()->reminder_sent_at);
        Mail::assertSent(NotificationMail::class, 1);
    }

    public function test_no_reminder_four_days_before_the_due_date(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-01-28'); // 4 days ahead: still too early

        $this->runCommand();

        $this->assertSame(0, NotificationLog::count());
        $this->assertNull($this->first($client)->fresh()->reminder_sent_at);
        Mail::assertNothingSent();
    }

    public function test_reminder_is_still_sent_on_the_due_date_itself_and_it_is_not_an_overdue_notice(): void
    {
        $this->makeClient();
        Carbon::setTestNow('2027-02-01'); // due today

        $this->runCommand();

        $this->assertSame(1, $this->logsOfType('Due Soon Reminder'));
        $this->assertSame(0, $this->logsOfType('Overdue Notice'));
    }

    public function test_the_same_reminder_is_never_sent_twice(): void
    {
        $this->makeClient();
        Carbon::setTestNow('2027-01-29');

        $this->runCommand();
        $this->runCommand();

        $this->assertSame(1, $this->logsOfType('Due Soon Reminder'));
        Mail::assertSent(NotificationMail::class, 1);
    }

    public function test_overdue_notice_goes_out_the_day_after_the_due_date(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-02-02'); // due 02-01, so 1 day overdue

        $this->runCommand();

        $this->assertSame(1, $this->logsOfType('Overdue Notice'));
        $this->assertNotNull($this->first($client)->fresh()->overdue_notice_sent_at);
    }

    public function test_overdue_notice_repeats_after_seven_days_but_not_before(): void
    {
        $this->makeClient();

        Carbon::setTestNow('2027-02-02');
        $this->runCommand();
        $this->assertSame(1, $this->logsOfType('Overdue Notice'));

        Carbon::setTestNow('2027-02-08'); // only 6 days after the first notice
        $this->runCommand();
        $this->assertSame(1, $this->logsOfType('Overdue Notice'));

        Carbon::setTestNow('2027-02-09'); // exactly 7 days after the first notice
        $this->runCommand();
        $this->assertSame(2, $this->logsOfType('Overdue Notice'));
    }

    public function test_a_fully_paid_invoice_gets_no_email(): void
    {
        $client = $this->makeClient();
        $invoice = $this->first($client);
        $invoice->update(['paid_amount' => 1000, 'paid_at' => '2027-01-20']);
        Carbon::setTestNow('2027-02-02'); // would be overdue if it were unpaid

        $this->runCommand();

        $this->assertSame(0, NotificationLog::where('invoice_id', $invoice->id)->count());
    }

    public function test_an_archived_client_gets_no_email(): void
    {
        $client = $this->makeClient();
        $client->delete(); // archived (soft delete)
        Carbon::setTestNow('2027-02-02');

        $this->runCommand();

        $this->assertSame(0, NotificationLog::count());
        Mail::assertNothingSent();
    }

    public function test_the_daily_limit_defers_the_remaining_notices_to_the_next_run(): void
    {
        $client = $this->makeClient();
        config(['invoicify.daily_email_limit' => 1]);
        Carbon::setTestNow('2027-04-02'); // all 3 invoices are overdue

        $this->runCommand();

        $this->assertSame(1, $this->logsOfType('Overdue Notice'));
        $this->assertSame(
            2,
            Invoice::where('client_id', $client->id)->whereNull('overdue_notice_sent_at')->count(),
            'The two notices over the limit must stay unsent so tomorrow\'s run picks them up.'
        );

        // Tomorrow the counter starts again, so the next run sends the deferred notices.
        Carbon::setTestNow('2027-04-03');
        $this->runCommand();
        $this->assertGreaterThan(1, $this->logsOfType('Overdue Notice'));
    }
}
