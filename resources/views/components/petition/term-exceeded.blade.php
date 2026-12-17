@use (App\Models\Petition)

@props ([
    'petition' => Petition::class,
])

@php
    $legalTermDays = $petition->legalTermDays();
@endphp

@if ($legalTermDays)
    <div class="description-list__item">
        <dt>{{ $legalTermDays->label() }}</dt>
        <dd>{{ $legalTermDays->days }}</dd>
    </div>
@endif
