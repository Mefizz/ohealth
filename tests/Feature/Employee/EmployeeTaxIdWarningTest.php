<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Livewire\Employee\EmployeeShow;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

/**
 * Non-blocking RNOKPP check digit and birth date warning of the employee form.
 */
class EmployeeTaxIdWarningTest extends TestCase
{
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockBasicDictionaries();
    }

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate:fresh', [
            '--path' => [
                database_path('migrations'),
                database_path('migrations/install'),
                database_path('migrations/update/0_1'),
            ],
            '--realpath' => true,
        ]);
    }

    public static function taxIds(): array
    {
        return [
            'valid number matching the birth date' => ['2659719350', '26.10.1972', null],
            'failed check digit' => ['2659719351', '26.10.1972', 'employees.tax_id_checksum_warning'],
            'birth date not encoded in the number' => ['2659719350', '27.10.1972', 'employees.tax_id_birth_date_warning'],
            'document number instead of a tax id' => ['123456789', '26.10.1972', null],
        ];
    }

    #[Test]
    #[DataProvider('taxIds')]
    public function tax_id_warning_checks_the_check_digit_and_the_encoded_birth_date(string $taxId, string $birthDate, ?string $warningKey): void
    {
        $component = $this->card();
        $component->set('form.party.taxId', $taxId)->set('form.party.birthDate', $birthDate);

        $this->assertSame($warningKey === null ? null : __($warningKey), $component->instance()->taxIdWarning());
    }

    private function card()
    {
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $legalEntity);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Олена',
            'last_name' => 'Коваль',
            'tax_id' => '2659719350',
            'birth_date' => '1972-10-26',
            'gender' => 'FEMALE',
        ]);

        $user = User::forceCreate([
            'email' => 'tax-id-warning-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'party_id' => $party->id,
            'uuid' => (string) Str::uuid(),
            'email_verified_at' => now(),
        ]);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_type' => Role::RECEPTIONIST->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'P10',
            'start_date' => '2020-01-01',
            'user_id' => $user->id,
            'party_id' => $party->id,
        ]);

        return Livewire::actingAs($user)->test(EmployeeShow::class, ['legalEntity' => $legalEntity, 'employee' => $employee]);
    }
}
