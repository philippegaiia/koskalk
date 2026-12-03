<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\WorkspaceRetrieval;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceWorkspaceRetrieval
{
    public function __construct(private readonly WorkspaceRetrieval $retrieval) {}

    public function handle(Request $request, Closure $next): Response
    {
        $isLivewireWrite = $request->routeIs('*livewire.update', 'livewire.upload-file');
        if ((! $request->is('dashboard', 'dashboard/*') && ! $isLivewireWrite)
            || $request->routeIs('account', 'account.*', 'billing.*')) {
            return $next($request);
        }

        $user = $request->user();
        $workspace = $user instanceof User ? $user->company(fresh: true) : null;
        $deadline = $workspace ? $this->retrieval->deadline($workspace) : null;

        if ($user instanceof User) {
            $request->attributes->set(WorkspaceRetrieval::MIDDLEWARE_WORKSPACE, [$user->id, $workspace]);
            if ($request->isMethodSafe()) {
                $request->attributes->set(WorkspaceRetrieval::CHECKED_WORKSPACE, [$user->id, $workspace]);
            }
        }

        if ($deadline === null) {
            return $next($request);
        }

        abort_if(now()->gte($deadline), 410);
        abort_if($isLivewireWrite, 403);
        abort_unless($request->isMethodSafe() || $request->routeIs(
            'workspace-retrieval.exports.store',
            'ingredients.export',
            'packaging-items.export',
            'recipes.workbench.print',
            'recipes.workbench.export',
            'production-bench.inventory.materials.export',
            'production-bench.inventory.stock-lots.export',
            'production-bench.production.picking.print',
        ), 403);

        $response = $request->routeIs('dashboard')
            ? redirect()->route('workspace-retrieval.show')
            : $next($request);

        return $response->setPrivate()->setCache(['no_store' => true]);
    }
}
