<?php

namespace App\Filament\Pages;

use App\Enums\WorkspaceClosureReviewOutcome;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceClosureReview;
use App\Services\WorkspaceClosureReviewQueue;
use App\Services\WorkspaceDeletionPreview;
use App\Services\WorkspacePurge;
use App\Services\WorkspaceRetrieval;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class WorkspaceClosureReviews extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.workspace-closure-reviews';

    protected static ?string $title = 'Workspace closure reviews';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    /** @var array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string}|null */
    #[Locked]
    public ?array $reviewPeriod = null;

    /** @var array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string}|null */
    #[Locked]
    public ?array $approvalPeriod = null;

    /** @var array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string}|null */
    #[Locked]
    public ?array $purgePeriod = null;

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
        $retrieval = app(WorkspaceRetrieval::class);

        return $table
            ->query(fn (): Builder => app(WorkspaceClosureReviewQueue::class)->workspaces())
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy(WorkspaceRetrieval::PAID_ACCESS_ENDED_AT))
            ->columns([
                TextColumn::make('name')->label('Workspace')->searchable(),
                TextColumn::make('owner.email')->label('Owner email')->searchable()->copyable(),
                TextColumn::make('retrieval_deadline')
                    ->label('Retrieval deadline (UTC)')
                    ->state(fn (Workspace $record) => $retrieval->deadline($record))
                    ->dateTime('d M Y, H:i')
                    ->description(fn (Workspace $record): string => $retrieval->deadline($record)?->isFuture()
                        ? 'Read-only access'
                        : 'Retrieval ended'),
                TextColumn::make('review_outcome')
                    ->label('Support review')
                    ->badge()
                    ->state(fn (Workspace $record): string => WorkspaceClosureReviewOutcome::tryFrom($record->review_outcome ?? '')?->getLabel() ?? 'Pending'),
                TextColumn::make('last_contacted_on')->label('Last contact')->date(),
                TextColumn::make('follow_up_on')->label('Follow up')->date()->sortable(),
                TextColumn::make('deletion_status')
                    ->label('Deletion approval')
                    ->badge()
                    ->state(fn (Workspace $record): ?string => match (true) {
                        filled($record->retention_hold_reason) => 'Retention hold',
                        filled($record->deletion_approved_at) => 'Approved',
                        default => null,
                    }),
            ])
            ->filters([
                TernaryFilter::make('due_for_review')
                    ->label('Retrieval period')
                    ->placeholder('All lapsed workspaces')
                    ->trueLabel('Retrieval ended')
                    ->falseLabel('Within 60 days')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where($retrieval->endDateSubquery(), '<=', $retrieval->closureReviewCutoff()),
                        false: fn (Builder $query): Builder => $query->where($retrieval->endDateSubquery(), '>', $retrieval->closureReviewCutoff()),
                    ),
            ])
            ->recordActions([
                $this->reviewAction($retrieval),
                $this->previewDeletionAction(),
                ActionGroup::make([
                    $this->approveDeletionAction($retrieval),
                    $this->permanentlyDeleteAction($retrieval),
                    $this->editRetentionHoldAction(),
                    $this->releaseRetentionHoldAction(),
                ]),
            ])
            ->emptyStateHeading('No lapsed workspaces to review');
    }

    private function approveDeletionAction(WorkspaceRetrieval $retrieval): Action
    {
        return Action::make('approveDeletion')
            ->label('Approve deletion')
            ->modalHeading('Approve workspace deletion')
            ->modalDescription('This records support approval for the current lapse. Workspace records and files stay in place.')
            ->modalSubmitActionLabel('Record approval')
            ->successNotificationTitle('Workspace deletion approval recorded')
            ->visible(fn (Workspace $record): bool => $record->review_outcome === WorkspaceClosureReviewOutcome::RecommendClosure->value
                && blank($record->retention_hold_reason)
                && blank($record->deletion_approved_at)
                && $retrieval->closureReviewCutoff()->gte($record->paid_access_ended_at))
            ->fillForm(function (Workspace $record): array {
                $this->approvalPeriod = [
                    'workspace_id' => $record->id,
                    'owner_user_id' => $record->owner_user_id,
                    'paid_access_ended_at' => $record->paid_access_ended_at,
                ];

                return [];
            })
            ->schema([
                TextInput::make('confirmation')
                    ->label('Workspace name')
                    ->helperText(fn (Workspace $record): string => 'Type “'.$record->name.'” to confirm.')
                    ->required(),
                Checkbox::make('exports_resolved')->label('All export requests handled by support are resolved.')->accepted(),
            ])
            ->action(function (array $data, Workspace $record, Action $action, WorkspaceClosureReviewQueue $queue): void {
                $reviewer = auth()->user();
                abort_unless($reviewer instanceof User, 403);
                $period = $this->approvalPeriod;
                abort_unless($period !== null && $period['workspace_id'] === $record->id, 409);

                try {
                    $queue->approveDeletion($reviewer, $period, $data['confirmation'], $data['exports_resolved']);
                } catch (ValidationException $exception) {
                    $errors = [];
                    $statePath = $this->getMountedActionSchema(mountedAction: $action)->getStatePath();

                    foreach ($exception->errors() as $field => $messages) {
                        $errors[$statePath.'.'.$field] = $messages;
                    }

                    throw ValidationException::withMessages($errors);
                }

                $action->success();
            });
    }

    private function permanentlyDeleteAction(WorkspaceRetrieval $retrieval): Action
    {
        return Action::make('permanentlyDelete')
            ->label('Permanently delete')
            ->color('danger')
            ->modalHeading('Permanently delete workspace')
            ->modalDescription('This permanently deletes the workspace records and queues their files for removal.')
            ->modalSubmitActionLabel('Permanently delete')
            ->successNotificationTitle('Workspace permanently deleted')
            ->visible(fn (Workspace $record, WorkspacePurge $purge): bool => $purge->isEnabled()
                && $record->review_outcome === WorkspaceClosureReviewOutcome::RecommendClosure->value
                && blank($record->retention_hold_reason)
                && filled($record->deletion_approved_at)
                && $retrieval->closureReviewCutoff()->gte($record->paid_access_ended_at))
            ->fillForm(function (Workspace $record): array {
                $this->purgePeriod = [
                    'workspace_id' => $record->id,
                    'owner_user_id' => $record->owner_user_id,
                    'paid_access_ended_at' => $record->paid_access_ended_at,
                ];

                return [];
            })
            ->modalContent($this->deletionPreview(...))
            ->schema([
                TextInput::make('confirmation')
                    ->label('Workspace ID')
                    ->helperText(fn (Workspace $record): string => 'Type '.$record->public_id.' to confirm.')
                    ->required()
                    ->rule('uuid'),
            ])
            ->action(function (array $data, Workspace $record, Action $action, WorkspacePurge $purge): void {
                $operator = auth()->user();
                abort_unless($operator instanceof User, 403);
                $period = $this->purgePeriod;
                abort_unless($period !== null && $period['workspace_id'] === $record->id, 409);

                try {
                    $purge->permanentlyDelete($operator, $period, $data['confirmation']);
                } catch (DomainException $exception) {
                    throw ValidationException::withMessages([
                        $this->getMountedActionSchema(mountedAction: $action)->getStatePath().'.confirmation' => $exception->getMessage(),
                    ]);
                }

                $action->success();
            });
    }

    private function editRetentionHoldAction(): Action
    {
        return Action::make('editRetentionHold')
            ->label('Set retention hold')
            ->modalDescription('The hold blocks deletion approval across billing periods and revokes existing approval.')
            ->successNotificationTitle('Workspace retention hold saved')
            ->fillForm(fn (Workspace $record): array => ['reason' => $record->retention_hold_reason])
            ->schema([Textarea::make('reason')->label('Internal reason')->required()->maxLength(2000)->rows(3)])
            ->action(function (array $data, Workspace $record, Action $action, WorkspaceClosureReviewQueue $queue): void {
                $reviewer = auth()->user();
                abort_unless($reviewer instanceof User, 403);

                $queue->editRetentionHold($reviewer, $record->id, $data['reason']);
                $action->success();
            });
    }

    private function releaseRetentionHoldAction(): Action
    {
        return Action::make('releaseRetentionHold')
            ->label('Release retention hold')
            ->visible(fn (Workspace $record): bool => filled($record->retention_hold_reason))
            ->requiresConfirmation()
            ->modalDescription('Confirm that the workspace no longer needs to be held. Deletion requires a fresh approval.')
            ->successNotificationTitle('Workspace retention hold released')
            ->action(function (Workspace $record, Action $action, WorkspaceClosureReviewQueue $queue): void {
                $reviewer = auth()->user();
                abort_unless($reviewer instanceof User, 403);

                $queue->editRetentionHold($reviewer, $record->id, null);
                $action->success();
            });
    }

    private function reviewAction(WorkspaceRetrieval $retrieval): Action
    {
        return Action::make('recordReview')
            ->label('Review')
            ->modalHeading('Review workspace')
            ->modalSubmitActionLabel('Save review')
            ->successNotificationTitle('Workspace review saved')
            ->fillForm(function (Workspace $record): array {
                $this->reviewPeriod = [
                    'workspace_id' => $record->id,
                    'owner_user_id' => $record->owner_user_id,
                    'paid_access_ended_at' => $record->paid_access_ended_at,
                ];

                return [
                    'outcome' => $record->review_outcome ?? WorkspaceClosureReviewOutcome::FollowUp->value,
                    'last_contacted_on' => $record->last_contacted_on,
                    'follow_up_on' => $record->follow_up_on,
                    'notes' => $record->review_notes,
                ];
            })
            ->schema([
                Select::make('outcome')
                    ->options(WorkspaceClosureReviewOutcome::class)
                    ->disableOptionWhen(fn (string $value, Workspace $record): bool => $value === WorkspaceClosureReviewOutcome::RecommendClosure->value
                        && $retrieval->deadline($record)?->isFuture())
                    ->required(),
                DatePicker::make('last_contacted_on')->label('Last contact date')->maxDate(today()),
                DatePicker::make('follow_up_on')->label('Next follow-up date'),
                Textarea::make('notes')->label('Internal notes')->maxLength(2000)->rows(3)
                    ->helperText('Record the agreed next step or reason for deferring closure. Keep payment details out of these notes.'),
            ])
            ->action(function (array $data, Workspace $record, Action $action, WorkspaceClosureReviewQueue $queue): void {
                $reviewer = auth()->user();
                abort_unless($reviewer instanceof User, 403);
                $period = $this->reviewPeriod;
                abort_unless($period !== null && $period['workspace_id'] === $record->id, 409);

                try {
                    $queue->record($reviewer, $period, $data);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages([
                        $this->getMountedActionSchema(mountedAction: $action)->getStatePath().'.outcome' => $exception->errors()['outcome'],
                    ]);
                }

                $action->success();
            });
    }

    private function previewDeletionAction(): Action
    {
        return Action::make('previewDeletion')
            ->label('Preview deletion')
            ->color('gray')
            ->modal()
            ->modalHeading('Workspace deletion preview')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent($this->deletionPreview(...));
    }

    private function deletionPreview(Workspace $record, WorkspaceDeletionPreview $preview): View
    {
        $reviewer = auth()->user();
        abort_unless($reviewer instanceof User, 403);

        return view('filament.pages.workspace-deletion-preview', $preview->for($reviewer, $record->id));
    }
}
