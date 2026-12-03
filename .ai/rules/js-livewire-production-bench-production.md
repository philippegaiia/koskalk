---
paths:
  - '{resources/js/production-editing*.js,app/Livewire/ProductionBench/Production/ProductionDetail.php}'
---

# Js Livewire Production Bench Production

## Task date receipts acknowledge individual inputs
Capture a draft when the command is requested, before waiting in the serialized queue. A task-date command persists one target but may return normalized sibling dates: update clean siblings and the matching submitted target, preserving rejected sibling dates and newer input. Never mark the entire task-date group saved after a single task succeeds.

## Observers poll a compact status endpoint
A window that does not hold the lease polls POST production-bench.production.editing.poll, which returns only status, can_edit, can_take_over, check_interval_seconds and per-production revision, status and holder. When nothing differs from the applied state, keep it without a Livewire call; on any difference, revision change, error or refusal, fall back to Livewire pollEditing, which owns stale, unavailable and access handling. Lease holders keep heartbeatEditing. The endpoint never writes, so it reuses the middleware's workspace read for its access checks (membership and grants are still queried) and carries no database-cache throttle, matching the Livewire route it replaces.
