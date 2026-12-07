<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InstallmentPlan;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\User;
use App\Services\InvoiceScheduleService;
use App\Services\LateFeeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Late-fee rule: 5% of the installment, charged once, when an invoice is still unpaid
 * MORE than 5 days after its due date. The grace period's last day (due date + 5) is free.
 * Every test pins "today" so the day-by-day boundaries are exact.
 */
class LateFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['invoicify.late_fee_percent' => 5, 'invoicify.late_fee_grace_days' => 5]);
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

    private function staff(): void
    {
        Sanctum::actingAs(User::create([
            'name' => 'Staff', 'email' => uniqid().'@example.com', 'password' => 'password123', 'role' => User::ROLE_STAFF,
        ]));
    }

    private function first(Client $client): Invoice
    {
        return Invoice::where('client_id', $client->id)->orderBy('sequence')->first();
    }

    private function pay(Client $client, float $amount, string $date)
    {
        return $this->postJson("/api/clients/{$client->id}/payments", ['amount' => $amount, 'mode' => 'Cash', 'paid_at' => $date]);
    }

    public function test_no_fee_on_the_last_day_of_the_grace_period(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-02-06'); // due 02-01 + 5 days

        $this->assertSame(0, app(LateFeeService::class)->assess());
        $this->assertEquals(0, $this->first($client)->late_fee);
    }

    public function test_fee_is_charged_the_day_after_the_grace_period(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-02-07'); // 6 days after the due date

        $this->assertSame(1, app(LateFeeService::class)->assess());
        $this->assertEquals(50, $this->first($client)->late_fee); // 5% of 1,000
        $this->assertSame(0, Invoice::where('client_id', $client->id)->where('sequence', '>', 1)->where('late_fee', '>', 0)->count());
    }

    public function test_fee_is_charged_only_once(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-02-07');

        app(LateFeeService::class)->assess();
        $this->assertSame(0, app(LateFeeService::class)->assess());

        Carbon::setTestNow('2027-02-20');
        app(LateFeeService::class)->assess();

        $this->assertEquals(50, $this->first($client)->late_fee);
    }

    public function test_fee_percent_is_configurable(): void
    {
        config(['invoicify.late_fee_percent' => 10]);
        $client = $this->makeClient();
        Carbon::setTestNow('2027-02-07');

        app(LateFeeService::class)->assess();

        $this->assertEquals(100, $this->first($client)->late_fee);
    }

    public function test_late_fees_can_be_turned_off(): void
    {
        config(['invoicify.late_fee_percent' => 0]);
        $client = $this->makeClient();
        Carbon::setTestNow('2027-03-15');

        $this->assertSame(0, app(LateFeeService::class)->assess());
        $this->assertSame(0, Invoice::where('late_fee', '>', 0)->count());
    }

    public function test_a_paid_invoice_never_gets_a_fee(): void
    {
        $client = $this->makeClient();
        $this->staff();
        Carbon::setTestNow('2027-02-06');
        $this->pay($client, 1000, '2027-02-06')->assertCreated();

        Carbon::setTestNow('2027-02-20');
        app(LateFeeService::class)->assess();

        $this->assertEquals(0, $this->first($client)->late_fee);
        $this->assertSame('Paid', $this->first($client)->status);
    }

    public function test_payment_on_the_last_grace_day_has_no_fee(): void
    {
        $client = $this->makeClient();
        $this->staff();
        Carbon::setTestNow('2027-02-06');

        $this->pay($client, 1000, '2027-02-06')->assertCreated();

        $invoice = $this->first($client);
        $this->assertEquals(0, $invoice->late_fee);
        $this->assertSame('Paid', $invoice->status);
    }

    public function test_payment_after_the_grace_period_must_also_cover_the_fee(): void
    {
        $client = $this->makeClient();
        $this->staff();
        Carbon::setTestNow('2027-02-07');

        $this->pay($client, 1000, '2027-02-07')->assertCreated();

        $invoice = $this->first($client);
        $this->assertEquals(1000, $invoice->paid_amount);
        $this->assertEquals(50, $invoice->late_fee);
        $this->assertEquals(50, $invoice->remaining);
        $this->assertSame('Overdue', $invoice->status);

        $this->pay($client, 50, '2027-02-07')->assertCreated();

        $this->assertSame('Paid', $this->first($client)->status);
        $this->assertEquals(2000, Client::find($client->id)->load('invoices')->balance);
    }

    public function test_balance_includes_the_fee_and_overpaying_it_is_rejected(): void
    {
        $client = $this->makeClient();
        $this->staff();
        Carbon::setTestNow('2027-02-07'); // owed: 3,000 + 50 fee = 3,050

        $this->pay($client, 3050.01, '2027-02-07')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->pay($client, 3050, '2027-02-07')->assertCreated();

        $this->assertEquals(0, Client::find($client->id)->load('invoices')->balance);
    }

    public function test_artisan_command_charges_due_fees(): void
    {
        $client = $this->makeClient();
        Carbon::setTestNow('2027-02-07');

        $this->artisan('invoicify:apply-late-fees')->assertExitCode(0);

        $this->assertEquals(50, $this->first($client)->late_fee);
    }
}
