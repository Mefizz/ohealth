<?php

declare(strict_types=1);

namespace Tests\Unit\Employee;

use App\Models\Employee\EmployeeRequest;
use App\Models\Employee\Employee;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmployeeRequestApprovedEmployeeMatchTest extends TestCase
{
    #[Test]
    public function dates_match_same_day_across_formats(): void
    {
        $this->assertTrue((new EmployeeRequest(['start_date' => '2024-03-15']))->startsOnSameDay('15.03.2024'));
        $this->assertTrue((new EmployeeRequest(['start_date' => '2024-03-15T10:00:00Z']))->startsOnSameDay('2024-03-15'));
        $this->assertFalse((new EmployeeRequest(['start_date' => '2024-03-15']))->startsOnSameDay('2024-03-16'));
        $this->assertFalse((new EmployeeRequest(['start_date' => null]))->startsOnSameDay('2024-03-15'));
        $this->assertFalse((new EmployeeRequest(['start_date' => '2024-03-15']))->startsOnSameDay(''));
    }

    #[Test]
    public function pick_from_approved_list_requires_position_type_and_date(): void
    {
        $request = new EmployeeRequest([
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
        ]);

        $match = $request->pickApprovedEmployee([
            [
                'uuid' => 'a-1',
                'position' => 'P1',
                'employee_type' => 'DOCTOR',
                'start_date' => '2024-01-11',
            ],
            [
                'uuid' => 'a-2',
                'position' => 'P1',
                'employee_type' => 'DOCTOR',
                'start_date' => '2024-01-10',
            ],
        ]);

        $this->assertSame('a-2', $match['uuid'] ?? null);
    }

    #[Test]
    public function pick_from_approved_list_rejects_a_single_candidate_for_another_position(): void
    {
        $request = new EmployeeRequest([
            'position' => 'OTHER',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
        ]);

        $match = $request->pickApprovedEmployee([
            [
                'uuid' => 'only-one',
                'position' => 'P1',
                'employee_type' => 'NURSE',
                'start_date' => '2020-01-01',
            ],
        ]);

        $this->assertNull($match);
    }

    #[Test]
    public function pick_from_approved_list_does_not_apply_a_linked_request_to_another_employee_with_matching_fields(): void
    {
        $request = new EmployeeRequest(['position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-10']);
        $request->setRelation('employee', new Employee(['uuid' => 'actual-employee']));
        $match = $request->pickApprovedEmployee([[
            'uuid' => 'other-employee', 'position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-10',
        ]]);
        $this->assertNull($match);
    }

    #[Test]
    public function pick_from_approved_list_does_not_guess_between_two_positions_with_identical_fields(): void
    {
        $request = new EmployeeRequest(['position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-10']);
        $fields = ['position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-10'];
        $match = $request->pickApprovedEmployee([
            ['uuid' => 'first'] + $fields, ['uuid' => 'second'] + $fields,
        ]);
        $this->assertNull($match);
    }

    #[Test]
    public function pick_from_approved_list_returns_null_when_ambiguous_without_match(): void
    {
        $request = new EmployeeRequest([
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
        ]);

        $match = $request->pickApprovedEmployee([
            [
                'uuid' => 'a-1',
                'position' => 'X',
                'employee_type' => 'DOCTOR',
                'start_date' => '2024-01-10',
            ],
            [
                'uuid' => 'a-2',
                'position' => 'Y',
                'employee_type' => 'DOCTOR',
                'start_date' => '2024-01-10',
            ],
        ]);

        $this->assertNull($match);
    }
}
