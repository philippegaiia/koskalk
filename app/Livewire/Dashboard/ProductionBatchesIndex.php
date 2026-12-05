<?php

namespace App\Livewire\Dashboard;

use App\Livewire\Concerns\NormalizesDatePickerState;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ProductionBatchPolicy;
use App\Services\CurrentAppUserResolver;
use App\Services\WorkspaceAuthorization;
use App\Support\NumberLocale;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Batch records from every formula of the selected company, plus the
 * signed-in user's own batches recorded before companies existed.
 */
class ProductionBatchesIndex extends Component implements HasForms
{
    use InteractsWithForms;
    use NormalizesDatePickerState;
    use WithPagination;

    private const array ALLOWED_PER_PAGE = [10, 25, 50, 100];

    /**
     * Sortable columns and the direction each starts in when first chosen.
     *
     * @var array<string, 'asc'|'desc'>
     */
    private const array SORT_DEFAULT_DIRECTIONS = ['date' => 'desc', 'product' => 'asc'];

    #[Locked]
    public ?int $destinationWorkspaceId = null;

    #[Locked]
    public string $currentNumberLocale = 'en_US';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    #[Url(as: 'sort', except: 'date')]
    public string $sortField = 'date';

    #[Url(as: 'dir', except: 'desc')]
    public string $sortDirection = 'desc';

    public int $perPage = 25;

    public ?int $pendingDeleteId = null;

    public function mount(CurrentAppUserResolver $resolver): void
    {
        $user = $this->freshAuthenticatedUser() ?? $resolver->resolve();
        abort_unless($user instanceof User, 403);
        $workspace = $user->company(fresh: true);

        if ($workspace instanceof Workspace) {
            abort_unless(app(WorkspaceAuthorization::class)->canView($user, $workspace->id), 403);
        }

        $this->destinationWorkspaceId = $workspace?->id;
        $this->currentNumberLocale = NumberLocale::resolve($user->number_locale);
    }

    public function hydrate(): void
    {
        $user = $this->freshAuthenticatedUser();
        abort_unless($user instanceof User, 403);
        $workspace = $user->company(fresh: true);
        abort_unless($workspace?->id === $this->destinationWorkspaceId, 403);

        if ($workspace instanceof Workspace) {
            abort_unless(app(WorkspaceAuthorization::class)->canView($user, $workspace->id), 403);
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->dateFrom = $this->normalizeDatePickerState($this->dateFrom);

        if ($this->dateFrom !== '' && $this->dateTo !== '' && $this->dateFrom > $this->dateTo) {
            $this->dateTo = $this->dateFrom;
        }

        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->dateTo = $this->normalizeDatePickerState($this->dateTo);

        if ($this->dateFrom !== '' && $this->dateTo !== '' && $this->dateTo < $this->dateFrom) {
            $this->dateFrom = $this->dateTo;
        }

        $this->resetPage();
    }

    public function filterDatesForm(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('dateFrom')
                ->label(__('batch_log.index.from_label'))
                ->hiddenLabel()
                ->placeholder(__('batch_log.index.from'))
                ->native(false)
                ->displayFormat('d/m/Y')
                ->maxDate(fn (Get $get): ?string => filled($get('dateTo')) ? $this->normalizeDatePickerState((string) $get('dateTo')) : null)
                ->live(),
            DatePicker::make('dateTo')
                ->label(__('batch_log.index.to_label'))
                ->hiddenLabel()
                ->placeholder(__('batch_log.index.to'))
                ->native(false)
                ->displayFormat('d/m/Y')
                ->minDate(fn (Get $get): ?string => filled($get('dateFrom')) ? $this->normalizeDatePickerState((string) $get('dateFrom')) : null)
                ->live(),
        ]);
    }

    public function sortBy(string $field): void
    {
        if (! array_key_exists($field, self::SORT_DEFAULT_DIRECTIONS)) {
            return;
        }

        $this->sortDirection = $this->sortField === $field
            ? ($this->normalizedSortDirection() === 'asc' ? 'desc' : 'asc')
            : self::SORT_DEFAULT_DIRECTIONS[$field];
        $this->sortField = $field;
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->perPage = $this->normalizedPerPage();
        $this->resetPage();
    }

    public function confirmDelete(int $id): void
    {
        $batch = ProductionBatch::query()->find($id);
        $user = $this->freshAuthenticatedUser();

        $this->pendingDeleteId = $batch instanceof ProductionBatch && $user?->can('delete', $batch) ? $batch->id : null;
    }

    public function cancelDelete(): void
    {
        $this->pendingDeleteId = null;
    }

    public function render(): View
    {
        $user = $this->freshAuthenticatedUser();
        $batches = $this->batches($user);
        $deletePermissions = $user instanceof User
            ? app(ProductionBatchPolicy::class)->historyPermissions($user, $batches->getCollection())
            : [];
        $batches->setCollection($batches->getCollection()
            ->filter(fn (ProductionBatch $batch): bool => isset($deletePermissions[$batch->id]))
            ->values());
        $pendingDeleteBatch = $this->pendingDeleteId === null ? null : ProductionBatch::query()->find($this->pendingDeleteId);

        return view('livewire.dashboard.production-batches-index', [
            'batches' => $batches,
            'deletePermissions' => $deletePermissions,
            'sortField' => $this->normalizedSortField(),
            'sortDirection' => $this->normalizedSortDirection(),
            'hasFilters' => $this->search !== '' || $this->validDate($this->dateFrom) !== null || $this->validDate($this->dateTo) !== null,
            'pendingDeleteBatch' => $pendingDeleteBatch instanceof ProductionBatch && $user?->can('delete', $pendingDeleteBatch) ? $pendingDeleteBatch : null,
        ]);
    }

    public function formattedNumber(mixed $value, int $maximumDecimals = 2): string
    {
        return $value === null ? '—' : NumberLocale::formatAdaptiveDecimal($value, 0, $maximumDecimals, $this->currentNumberLocale);
    }

    private function batches(?User $user): LengthAwarePaginator
    {
        $perPage = $this->normalizedPerPage();

        if (! $user instanceof User) {
            return ProductionBatch::query()->whereRaw('1 = 0')->paginate($perPage);
        }

        $search = mb_substr(trim($this->search), 0, 120);
        $dateFrom = $this->validDate($this->dateFrom);
        $dateTo = $this->validDate($this->dateTo);

        return ProductionBatch::query()
            ->where(function (Builder $query) use ($user): void {
                if ($this->destinationWorkspaceId !== null) {
                    $query->where('workspace_id', $this->destinationWorkspaceId);
                } else {
                    $query->whereRaw('1 = 0');
                }

                $query->orWhere(fn (Builder $legacyQuery): Builder => $legacyQuery
                    ->whereNull('workspace_id')
                    ->where('user_id', $user->id));
            })
            ->when($search !== '', fn (Builder $query): Builder => $query->where(
                fn (Builder $matches): Builder => $matches
                    ->whereLike('recipe_name', "%{$search}%")
                    ->orWhereLike('production_batch_number', "%{$search}%"),
            ))
            ->when($dateFrom !== null, fn (Builder $query): Builder => $query->whereDate('manufacture_date', '>=', $dateFrom))
            ->when($dateTo !== null, fn (Builder $query): Builder => $query->whereDate('manufacture_date', '<=', $dateTo))
            ->with(['recipe' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'public_id'])])
            ->when(
                $this->normalizedSortField() === 'product',
                fn (Builder $query): Builder => $query->orderBy('recipe_name', $this->normalizedSortDirection())->orderByDesc('manufacture_date'),
                fn (Builder $query): Builder => $query->orderBy('manufacture_date', $this->normalizedSortDirection()),
            )
            ->orderBy('id', $this->normalizedSortField() === 'date' ? $this->normalizedSortDirection() : 'desc')
            ->paginate($perPage);
    }

    private function validDate(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! Carbon::canBeCreatedFromFormat($value, 'Y-m-d')) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value)->toDateString() === $value ? $value : null;
    }

    private function normalizedSortField(): string
    {
        return array_key_exists($this->sortField, self::SORT_DEFAULT_DIRECTIONS) ? $this->sortField : 'date';
    }

    /**
     * @return 'asc'|'desc'
     */
    private function normalizedSortDirection(): string
    {
        return $this->sortDirection === 'asc' ? 'asc' : 'desc';
    }

    private function normalizedPerPage(): int
    {
        return in_array($this->perPage, self::ALLOWED_PER_PAGE, true) ? $this->perPage : 25;
    }

    private function freshAuthenticatedUser(): ?User
    {
        $userId = auth()->id();

        return $userId === null ? null : User::query()->find($userId);
    }
}
