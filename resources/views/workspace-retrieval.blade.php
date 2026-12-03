@extends('layouts.app-shell')

@section('title', __('account.retrieval.heading').' · '.config('app.name'))
@section('page_heading', __('account.retrieval.heading'))

@section('content')
    <div class="mx-auto grid w-full max-w-app gap-6">
        <section class="sk-card space-y-4 p-6">
            <h2 class="text-xl font-semibold">{{ $workspace->name }}</h2>
            <p>{{ __('account.retrieval.until', ['date' => $deadline->locale(app()->getLocale())->isoFormat('LLL'), 'zone' => $deadline->format('T')]) }}</p>

            @if ($isOwner)
                <div class="flex flex-wrap items-center gap-3">
                    <a href="{{ route('account') }}#account-billing-heading" class="sk-btn sk-btn-primary min-h-11">{{ __('account.retrieval.reactivate') }}</a>

                    @if ($export?->status === 'ready')
                        <a href="{{ route('file-exports.download', $export) }}" class="sk-btn sk-btn-outline min-h-11 gap-2 whitespace-nowrap">
                            <x-action-icon name="download" />{{ __('account.retrieval.download') }}
                        </a>
                    @elseif (in_array($export?->status, ['pending', 'processing'], true))
                        <p role="status">{{ __('account.retrieval.preparing') }}</p>
                        <a href="{{ route('workspace-retrieval.show') }}" class="sk-btn sk-btn-outline min-h-11">{{ __('account.retrieval.refresh') }}</a>
                    @else
                        <form method="POST" action="{{ route('workspace-retrieval.exports.store') }}">
                            @csrf
                            <input type="hidden" name="workspace" value="{{ $workspace->public_id }}">
                            <button type="submit" class="sk-btn sk-btn-outline min-h-11 gap-2 whitespace-nowrap">
                                <x-action-icon name="download" />{{ __('account.retrieval.download') }}
                            </button>
                        </form>
                    @endif
                </div>

                @if ($export?->status === 'failed')
                    <p role="alert">{{ $export->error }}</p>
                @endif
                @error('export')
                    <p role="alert">{{ $message }}</p>
                @enderror
            @endif
        </section>

        @foreach ([
            ['items' => $recipes, 'heading' => 'navigation.items.formulas'],
            ['items' => $runs, 'heading' => 'account.retrieval.production'],
        ] as $group)
            @if ($group['items']->count())
                <section class="sk-card space-y-3 p-6">
                    <h2 class="text-lg font-semibold">{{ __($group['heading']) }}</h2>
                    <ul class="divide-y divide-[var(--color-line)]">
                        @foreach ($group['items'] as $record)
                            <li class="flex flex-wrap items-center justify-between gap-3 py-2">
                                <span>{{ $record instanceof \App\Models\Recipe ? $record->name : ($record->batch_number ?? $record->planning_batch_number).' '.$record->recipe_name_snapshot }}</span>
                                <a href="{{ $record instanceof \App\Models\Recipe ? route('recipes.print.recipe', $record->public_id) : route('production-bench.production.print', ['productionRun' => $record->public_id, 'workspace' => $workspace->public_id]) }}"
                                    class="sk-btn sk-btn-outline min-h-11 gap-2 whitespace-nowrap">
                                    <x-action-icon name="printer" />{{ __('account.retrieval.print') }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    {{ $group['items']->withQueryString()->links() }}
                </section>
            @endif
        @endforeach
    </div>
@endsection
