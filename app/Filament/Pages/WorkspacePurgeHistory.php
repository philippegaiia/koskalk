<?php

namespace App\Filament\Pages;

use App\Models\WorkspaceClosureReview;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class WorkspacePurgeHistory extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.workspace-purge-history';

    protected static ?string $title = 'Workspace purge history';

    public static function getNavigationGroup(): ?string
    {
        return 'Access';
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('review', WorkspaceClosureReview::class) ?? false;
    }

    public function boot(): void
    {
        Gate::authorize('review', WorkspaceClosureReview::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (int $page, int $recordsPerPage): LengthAwarePaginator => DB::table('workspace_purges')
                ->orderByDesc('id')
                ->paginate($recordsPerPage, ['*'], 'page', $page)
                ->through(fn (object $record): array => (array) $record))
            ->columns([
                TextColumn::make('workspace_public_id')->label('Workspace ID')->copyable(),
                TextColumn::make('approved_by_user_id')->label('Approving admin ID')->placeholder('Unavailable'),
                TextColumn::make('approved_at')->label('Approved (UTC)')->dateTime('d M Y, H:i', 'UTC'),
                TextColumn::make('purged_by_user_id')->label('Deleting admin ID'),
                TextColumn::make('purged_at')->label('Deleted (UTC)')->dateTime('d M Y, H:i', 'UTC'),
                TextColumn::make('files_queued')->label('Files queued')->numeric(),
                TextColumn::make('file_cleanup')
                    ->label('File cleanup')
                    ->badge()
                    ->state(fn (array $record): string => $record['file_cleanup_completed_at'] === null ? 'Pending' : 'Complete')
                    ->color(fn (string $state): string => $state === 'Pending' ? 'warning' : 'success'),
                TextColumn::make('file_cleanup_completed_at')->label('Cleanup finished (UTC)')->dateTime('d M Y, H:i', 'UTC'),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateHeading('No workspaces have been purged');
    }
}
