<?php

declare(strict_types=1);

namespace App\Models\Person;

use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\MergedPersonStatus;
use App\Enums\User\Role;
use App\Models\CarePlan;
use App\Models\ConfidantPersonRelationshipRequest;
use App\Models\Declaration;
use App\Models\DeclarationRequest;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\DetectedIssue;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DeviceAssociation;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\MedicalEvents\Sql\Specimen;
use App\Models\MergedPerson;
use App\Models\User;
use App\Models\Relations\ConfidantPerson;
use App\Models\Relations\PersonName;
use App\Models\Relations\PersonVerificationDetail;
use App\Models\MedicalEvents\Sql\Approval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Person extends BasePerson
{
    public function __construct()
    {
        parent::__construct();
        $this->mergeFillable(['verification_status', 'death_date']);
    }

    protected $table = 'persons';

    protected $hidden = [
        'patient_signed',
        'process_disclosure_data_consent',
        'created_at',
        'updated_at'
    ];

    public function encounters(): HasMany
    {
        return $this->hasMany(Encounter::class);
    }

    public function episodes(): HasMany
    {
        return $this->hasMany(Episode::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function specimens(): HasMany
    {
        return $this->hasMany(Specimen::class);
    }

    public function detectedIssues(): HasMany
    {
        return $this->hasMany(DetectedIssue::class);
    }

    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class);
    }

    public function deviceAssociations(): HasMany
    {
        return $this->hasMany(DeviceAssociation::class);
    }

    /**
     * Persons and prepersons merged into this person.
     *
     * @return HasMany
     */
    public function mergedPersons(): HasMany
    {
        return $this->hasMany(MergedPerson::class);
    }

    public function deviceDispenses(): HasMany
    {
        return $this->hasMany(DeviceDispense::class);
    }

    public function declarations(): HasMany
    {
        return $this->hasMany(Declaration::class);
    }

    public function declarationRequests(): HasMany
    {
        return $this->hasMany(DeclarationRequest::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function personRequest(): HasOne
    {
        return $this->hasOne(PersonRequest::class);
    }

    /**
     * Requests that registered the person or changed their data.
     *
     * @return HasMany
     */
    public function personRequests(): HasMany
    {
        return $this->hasMany(PersonRequest::class);
    }

    /**
     * The person's name groups, one per language.
     *
     * @return HasMany
     */
    public function names(): HasMany
    {
        return $this->hasMany(PersonName::class);
    }

    /**
     * The person's verification result per registry.
     *
     * @return HasMany
     */
    public function verificationDetails(): HasMany
    {
        return $this->hasMany(PersonVerificationDetail::class);
    }

    /**
     * How many people do I represent as a confidant person.
     *
     * @return HasMany
     */
    public function confidantFor(): HasMany
    {
        return $this->hasMany(ConfidantPerson::class, 'person_id');
    }

    /**
     * Who is MY confidant persons.
     *
     * @return HasMany
     */
    public function confidantPersons(): HasMany
    {
        return $this->hasMany(ConfidantPerson::class, 'subject_person_id');
    }

    /**
     * List of requests for adding confidant person.
     *
     * @return HasMany
     */
    public function confidantPersonRelationshipRequests(): HasMany
    {
        return $this->hasMany(ConfidantPersonRelationshipRequest::class, 'person_id');
    }

    public function approvals(): MorphMany
    {
        return $this->morphMany(Approval::class, 'approvable');
    }

    /**
     * Filter the persons having the birth date and a name group with the given first and last names, in either order.
     * Letter case and surrounding spaces are ignored.
     *
     * @param  Builder  $query
     * @param  string  $firstName
     * @param  string  $lastName
     * @param  string  $birthDate  Date as Y-m-d
     * @return Builder
     */
    #[Scope]
    protected function identifiedBy(Builder $query, string $firstName, string $lastName, string $birthDate): Builder
    {
        $firstName = trim($firstName);
        $lastName = trim($lastName);

        return $query->where('birth_date', $birthDate)->whereHas(
            'names',
            static fn (Builder $name): Builder => $name->where(
                static fn (Builder $direct): Builder => $direct->whereLike('first_name', $firstName)
                    ->whereLike('last_name', $lastName)
            )->orWhere(
                static fn (Builder $swapped): Builder => $swapped->whereLike('first_name', $lastName)
                    ->whereLike('last_name', $firstName)
            )
        );
    }

    /**
     * Filter the patients whose care plans the user synchronizes: the ones with an active declaration, for an owner
     * with any doctor of the legal entity, for others with themselves, and the ones who already have care plans there.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function withCarePlansSyncedBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        $declarations = Declaration::active()->filterByLegalEntityId($legalEntity->id);

        if (!$user->hasAllowedRole(Role::OWNER)) {
            $declarations->forEmployees($user->party->employees()->whereLegalEntityId($legalEntity->id)->pluck('id')->all());
        }

        return $query->where(static fn(Builder $patients): Builder => $patients
            ->whereIn('id', $declarations->select('person_id'))
            ->orWhereIn('id', CarePlan::whereLegalEntityId($legalEntity->id)->select('person_id')));
    }

    /**
     * Filter the records of this person and of the persons and prepersons merged into it.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function filterRecordsWithMerged(Builder $query): Builder
    {
        $mergedPersons = $this->mergedPersons()
            ->whereStatus(MergedPersonStatus::MERGED)
            ->get(['merged_person_id', 'merged_preperson_id']);

        $personIds = [$this->id, ...$mergedPersons->pluck('mergedPersonId')->filter()];
        $prepersonIds = $mergedPersons->pluck('mergedPrepersonId')->filter()->all();

        return $query->where(
            static fn (Builder $record): Builder => $record->whereIn('person_id', $personIds)
                ->orWhereIn('preperson_id', $prepersonIds)
        );
    }

    /**
     * Whether the confidant person relationships tell that the person is themselves represented on any basis
     * other than a birth certificate. Being represented on such a basis bars the person from acting as a
     * legal representative in turn.
     *
     * @param  array  $relationships  Relationships as the Get Confidant Person relationships method returns them
     * @return bool
     */
    public static function isRepresentedByConfidant(array $relationships): bool
    {
        return collect($relationships)->contains(static function (array $relationship): bool {
            $isActive = empty($relationship['active_to'])
                || CarbonImmutable::parse($relationship['active_to'])->isFuture();

            return $isActive && !collect($relationship['documents_relationship'] ?? [])->contains(
                static fn (array $document): bool => in_array(
                    $document['type'] ?? null,
                    ['BIRTH_CERTIFICATE', 'BIRTH_CERTIFICATE_FOREIGN'],
                    true
                )
            );
        });
    }

    /**
     * Whether the authentication methods hold an OTP method that is still active. A person without one cannot
     * act as a legal representative.
     *
     * @param  array  $authenticationMethods  Methods as the Get Person authentication methods method returns them
     * @return bool
     */
    public static function hasActiveOtpAuthenticationMethod(array $authenticationMethods): bool
    {
        return collect($authenticationMethods)->contains(static function (array $authenticationMethod): bool {
            if (($authenticationMethod['type'] ?? null) !== AuthenticationMethod::OTP->value) {
                return false;
            }

            return empty($authenticationMethod['ehealth_ended_at'])
                || CarbonImmutable::parse($authenticationMethod['ehealth_ended_at'])->isFuture();
        });
    }
}
