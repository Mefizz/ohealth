@include('livewire.care-plan.parts.doctors', ['doctors' => $this->doctors])
@include('livewire.care-plan.parts.patient_data')
@include('livewire.care-plan.parts.care_plan_data', [
    'categories' => $dictionaries['eHealth/care_plan_categories'] ?? [],
    'allowedCategoryCodes' => $form->allowedCategories,
])
@include('livewire.care-plan.parts.condition_diagnosis', ['diagnoses' => $this->diagnoses])
@include('livewire.care-plan.parts.supporting_information', ['availableEpisodes' => $this->availableEpisodes])
@include('livewire.care-plan.parts.additional_info', ['context' => 'create'])

@if ($errors->any())
    <p role="alert" class="text-error mt-6">{{ $errors->first() }}</p>
@endif
