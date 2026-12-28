<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class ActivityDocumentReferencesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_activity_lists_only_documents_with_its_identifier_uuid(): void
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE']);
        $activity = new CarePlanActivity(['uuid' => (string) Str::uuid(), 'kind' => 'service_request']);

        foreach (['OWN-REF' => $activity->uuid, 'OTHER-REF' => (string) Str::uuid()] as $number => $activityUuid) {
            ServiceRequestRequest::create([
                'uuid' => (string) Str::uuid(), 'person_id' => $person->id, 'status' => 'completed',
                'service_id' => (string) Str::uuid(), 'request_number' => $number, 'based_on_id' => Identifier::create(['value' => $activityUuid])->id,
            ]);
        }

        $this->assertSame(['OWN-REF'], $activity->requests()->pluck('request_number')->all());
    }
}
