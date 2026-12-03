@php
    $recordLabels = [
        'recipes' => 'Saved formulas',
        'ingredients' => 'Workspace ingredients',
        'packaging_items' => 'Packaging items',
        'product_collections' => 'Product collections',
        'production_runs' => 'Production runs',
        'production_batches' => 'Recorded recipe batches',
        'production_documents' => 'Production documents',
        'stock_lots' => 'Stock lots',
        'stock_movements' => 'Stock movements',
        'suppliers' => 'Suppliers',
        'purchase_orders' => 'Purchase orders',
        'goods_receipts' => 'Goods receipts',
        'dossier_evidence_items' => 'Dossier evidence items',
        'dossier_evidence_files' => 'Dossier file references',
        'media_assets' => 'Media assets',
        'file_exports' => 'Export records',
        'workspace_members' => 'Team memberships',
        'workspace_invitations' => 'Workspace invitations',
    ];
@endphp

<div class="space-y-5">
    <div>
        <p class="font-medium">{{ $workspace_name }}</p>
        <p class="text-sm">{{ $review?->getLabel() ?? 'Support review pending' }}</p>
        <p class="text-sm">
            {{ $retrieval_deadline->isFuture() ? 'Retrieval ends' : 'Retrieval ended' }}
            {{ $retrieval_deadline->format('d M Y, H:i') }} UTC
        </p>
    </div>

    <x-filament::section heading="Before deletion">
        <dl class="space-y-2 text-sm">
            <div class="flex justify-between gap-4"><dt>Open export jobs</dt><dd>{{ $open_exports }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Uploads still processing</dt><dd>{{ $open_uploads }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Active formula offers</dt><dd>{{ $open_shares }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Formulas with a legacy ownership link only</dt><dd>{{ $legacy_recipes }}</dd></div>
            <div class="flex justify-between gap-4"><dt>Ingredients with a legacy ownership link only</dt><dd>{{ $legacy_ingredients }}</dd></div>
        </dl>
        @if ($records['production_batches'] > 0)
            <p class="mt-3 text-sm">Recorded recipe batches block a direct workspace deletion.</p>
        @endif
        <p class="mt-3 text-sm">Resolve any outstanding export requests and retention holds before approving deletion.</p>
    </x-filament::section>

    <x-filament::section heading="Workspace records">
        <dl class="space-y-2 text-sm">
            @foreach ($records as $key => $count)
                <div class="flex justify-between gap-4"><dt>{{ $recordLabels[$key] }}</dt><dd>{{ $count }}</dd></div>
            @endforeach
        </dl>
        <p class="mt-3 text-sm">Related records and stored files also need cleanup.</p>
    </x-filament::section>

    <x-filament::section heading="Outside this workspace">
        <dl class="text-sm">
            <div class="flex justify-between gap-4"><dt>Accepted copies in other workspaces</dt><dd>{{ $accepted_outgoing_copies }}</dd></div>
        </dl>
        <p class="mt-3 text-sm">Keep accepted copies and user accounts. Handle account erasure through the separate privacy process.</p>
    </x-filament::section>
</div>
