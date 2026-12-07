<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = 'Name,Email,Phone,Property Name,Property Type,Total Price,Monthly Amount,Term Months,First Due Date';

    private function login(string $role = User::ROLE_STAFF): void
    {
        Sanctum::actingAs(User::create([
            'name' => 'Staff', 'email' => uniqid().'@example.com', 'password' => 'password123', 'role' => $role,
        ]));
    }

    private function upload(string ...$lines): \Illuminate\Testing\TestResponse
    {
        $csv = implode("\n", array_merge([self::HEADER], $lines));

        return $this->postJson('/api/clients/import', [
            'file' => UploadedFile::fake()->createWithContent('clients.csv', $csv),
        ]);
    }

    public function test_valid_file_creates_clients_invoices_and_logins(): void
    {
        $this->login();

        $this->upload(
            'Maria Santos,maria@example.com,9175550142,"Unit 12B, Sunview",Residential Condominium,"₱1,850,000",8500,12,2027-01-15',
            'Juan Dela Cruz,juan@example.com,,Lot 4,Open Lot,950000,12000,6,01/20/2027',
        )->assertCreated()
            ->assertJsonPath('imported', 2)
            ->assertJsonCount(2, 'clients');

        $this->assertSame(2, Client::count());
        $this->assertSame(18, Invoice::count()); // 12 + 6
        $this->assertSame(2, User::where('role', User::ROLE_CLIENT)->count());
        $this->assertSame('09175550142', Client::where('email', 'maria@example.com')->value('phone'));
        $this->assertSame('2027-01-20', Invoice::whereHas('client', fn ($q) => $q->where('email', 'juan@example.com'))->orderBy('sequence')->first()->due_date->toDateString());
    }

    public function test_bad_row_is_rejected_but_good_rows_are_imported(): void
    {
        $this->login();

        $this->upload(
            'Maria Santos,maria@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            'Bad Row,not-an-email,,Unit 2,Open Lot,1000,100,10,2027-01-15',
        )->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('rejected', 1)
            ->assertJsonPath('rowErrors.0.row', 3);

        $this->assertSame(1, Client::count());
        $this->assertSame('maria@example.com', Client::first()->email);
    }

    public function test_blank_required_field_is_reported_with_row_number(): void
    {
        $this->login();

        $this->upload(
            'Maria Santos,maria@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            ',blank@example.com,,Unit 2,Open Lot,1000,100,10,2027-01-15',
        )->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('rowErrors.0.row', 3);

        $this->assertSame(1, Client::count());
    }

    public function test_wrong_date_and_wrong_number_are_rejected(): void
    {
        $this->login();

        $this->upload(
            'Good One,good@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            'Bad Date,date@example.com,,Unit 2,Open Lot,1000,100,10,not-a-date',
            'Bad Number,num@example.com,,Unit 3,Open Lot,abc,100,10,2027-01-15',
        )->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('rejected', 2)
            ->assertJsonPath('rowErrors.0.row', 3)
            ->assertJsonPath('rowErrors.1.row', 4);

        $this->assertSame(1, Client::count());
    }

    public function test_duplicate_email_in_file_is_rejected_but_first_row_is_kept(): void
    {
        $this->login();

        $this->upload(
            'A,same@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            'B,same@example.com,,Unit 2,Open Lot,1000,100,10,2027-01-15',
        )->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('rowErrors.0.row', 3);

        $this->assertSame(1, Client::count());
        $this->assertSame('A', Client::first()->name);
    }

    public function test_email_that_already_exists_in_the_system_is_rejected(): void
    {
        $this->login();
        Client::create(['name' => 'Existing', 'email' => 'taken@example.com']);

        $this->upload(
            'New Person,taken@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            'Other Person,other@example.com,,Unit 2,Open Lot,1000,100,10,2027-01-15',
        )->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('rowErrors.0.row', 2);

        $this->assertSame(2, Client::count()); // the existing one + Other Person
    }

    public function test_messy_file_imports_good_rows_and_reports_every_bad_row(): void
    {
        $this->login();

        // Row 2 good, 3 blank name, 4 bad date, 5 bad number, 6 duplicate of row 2, 7 good.
        $response = $this->upload(
            'Maria Santos,maria@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            ',blank@example.com,,Unit 2,Open Lot,1000,100,10,2027-01-15',
            'Bad Date,date@example.com,,Unit 3,Open Lot,1000,100,10,not-a-date',
            'Bad Number,num@example.com,,Unit 4,Open Lot,abc,100,10,2027-01-15',
            'Maria Again,maria@example.com,,Unit 5,Open Lot,1000,100,10,2027-01-15',
            'Juan Dela Cruz,juan@example.com,,Unit 6,Open Lot,2000,200,10,2027-01-15',
        );

        $response->assertCreated()
            ->assertJsonPath('imported', 2)
            ->assertJsonPath('rejected', 4)
            ->assertJsonCount(4, 'rowErrors');

        $this->assertSame([3, 4, 5, 6], array_column($response->json('rowErrors'), 'row'));
        $this->assertSame(2, Client::count());
    }

    public function test_file_with_only_bad_rows_imports_nothing(): void
    {
        $this->login();

        $this->upload(
            'Bad Row,not-an-email,,Unit 1,Open Lot,1000,100,10,2027-01-15',
            ',blank@example.com,,Unit 2,Open Lot,1000,100,10,2027-01-15',
        )->assertStatus(422)
            ->assertJsonPath('imported', 0)
            ->assertJsonCount(2, 'rowErrors');

        $this->assertSame(0, Client::count());
    }

    public function test_missing_column_is_reported(): void
    {
        $this->login();

        $this->postJson('/api/clients/import', [
            'file' => UploadedFile::fake()->createWithContent('clients.csv', "Name,Email\nA,a@example.com"),
        ])->assertStatus(422);
    }

    public function test_clients_cannot_import(): void
    {
        $this->login(User::ROLE_CLIENT);

        $this->upload('A,a@example.com,,Unit 1,Open Lot,1000,100,10,2027-01-15')->assertForbidden();
    }
}
