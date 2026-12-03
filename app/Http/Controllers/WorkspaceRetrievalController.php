<?php

namespace App\Http\Controllers;

use App\Enums\FileExportType;
use App\Models\FileExport;
use App\Models\ProductionRun;
use App\Models\Recipe;
use App\Models\User;
use App\Models\Workspace;
use App\Services\QueuedFileExports;
use App\Services\WorkspaceAuthorization;
use App\Services\WorkspaceRetrieval;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class WorkspaceRetrievalController extends Controller
{
    public function show(Request $request, WorkspaceAuthorization $authorization, WorkspaceRetrieval $retrieval): View|RedirectResponse
    {
        $actor = $request->user();
        $workspace = $authorization->selectedWorkspace($actor);
        abort_unless($workspace instanceof Workspace, 403);

        $deadline = $retrieval->deadline($workspace);
        if ($deadline === null) {
            return redirect()->route('dashboard');
        }

        $isOwner = $workspace->owner_user_id === $actor->id;

        return view('workspace-retrieval', [
            'workspace' => $workspace,
            'deadline' => $deadline,
            'isOwner' => $isOwner,
            'export' => $isOwner ? FileExport::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $actor->id)
                ->where('type', FileExportType::WorkspaceArchive)
                ->where('expires_at', '>', now())
                ->latest('id')
                ->first() : null,
            'recipes' => Recipe::withoutGlobalScopes()->where('workspace_id', $workspace->id)
                ->whereHas('currentVersion', fn ($query) => $query->whereNotNull('saved_at'))
                ->orderBy('id')->paginate(25, ['id', 'public_id', 'name'], 'recipes-page'),
            'runs' => ProductionRun::query()->where('workspace_id', $workspace->id)
                ->where('status', '!=', 'cancelled')
                ->orderByDesc('id')->paginate(25, ['id', 'public_id', 'batch_number', 'planning_batch_number', 'recipe_name_snapshot'], 'runs-page'),
        ]);
    }

    public function store(Request $request, QueuedFileExports $exports): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $workspace = $request->validate(['workspace' => ['required', 'uuid']])['workspace'];
        $exports->request($actor, FileExportType::WorkspaceArchive, ['format' => 'zip', 'workspace' => $workspace]);

        return redirect()->route('workspace-retrieval.show');
    }
}
