<?php

namespace App\Http\Controllers;

use App\Http\Requests\PollProductionEditingRequest;
use App\Http\Requests\ReleaseProductionEditingRequest;
use App\Models\ProductionRun;
use App\Models\Workspace;
use App\Services\ProductionBenchAccess;
use App\Services\ProductionEditingService;
use App\Services\WorkspaceAuthorization;
use Illuminate\Http\JsonResponse;

class ProductionEditingController extends Controller
{
    /**
     * Read-only observer poll. It writes nothing, so its access checks may
     * reuse the workspace the middleware read for this request, as a GET does.
     */
    public function poll(PollProductionEditingRequest $request, WorkspaceAuthorization $authorization, ProductionEditingService $editing): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $state = $authorization->withSelection($actor, function (?Workspace $workspace) use ($actor, $data, $editing): array {
            abort_unless($workspace?->public_id === $data['workspace'], 403);
            $ids = ProductionRun::query()->where('workspace_id', $workspace->id)
                ->whereIn('public_id', $data['production_ids'])->orderBy('id')->pluck('id')->all();
            abort_unless(count($ids) === count($data['production_ids']), 404);

            return $editing->status($actor, $workspace->id, $ids, $data['token']);
        }, useMiddlewareRead: true);

        return response()->json([
            'status' => $state['status'],
            'can_edit' => $state['can_edit'],
            'can_take_over' => $state['can_take_over'],
            'check_interval_seconds' => $state['check_interval_seconds'],
            'productions' => collect($state['productions'])->map(fn (array $production): array => [
                'revision' => $production['revision'],
                'status' => $production['status'],
                'holder_name' => $production['holder_name'],
            ])->all(),
        ]);
    }

    public function release(ReleaseProductionEditingRequest $request, WorkspaceAuthorization $authorization, ProductionBenchAccess $access, ProductionEditingService $editing): JsonResponse
    {
        $actor = $request->user()->fresh();
        $workspace = $authorization->selectedWorkspace($actor);
        abort_unless($workspace !== null, 403);
        $access->assertReadable($actor, $workspace);
        $data = $request->validated();
        $ids = ProductionRun::query()->where('workspace_id', $workspace->id)->whereIn('public_id', $data['production_ids'])->orderBy('id')->pluck('id')->all();
        if ($ids !== []) {
            $editing->release($actor, $workspace->id, $ids, $data['token']);
        }

        return response()->json(['ok' => true]);
    }
}
