@props(['field', 'label', 'sortField', 'sortDirection'])

@php
    $isActive = $sortField === $field;
    $isAscending = $isActive && $sortDirection === 'asc';
@endphp

<th scope="col" aria-sort="{{ $isActive ? ($isAscending ? 'ascending' : 'descending') : 'none' }}" {{ $attributes }}>
    <button type="button" wire:click="sortBy('{{ $field }}')" class="sk-table-sort-button group">
        {{ $label }}
        @if (! $isActive)
            <x-heroicon-m-chevron-up-down data-sort-icon="none" class="size-3.5 opacity-40 transition group-hover:opacity-80" aria-hidden="true" />
        @elseif ($isAscending)
            <x-heroicon-m-arrow-up data-sort-icon="ascending" class="size-3.5 text-[var(--color-ink-strong)]" aria-hidden="true" />
        @else
            <x-heroicon-m-arrow-down data-sort-icon="descending" class="size-3.5 text-[var(--color-ink-strong)]" aria-hidden="true" />
        @endif
    </button>
</th>
