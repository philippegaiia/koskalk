---
paths:
  - 'app/Policies/**'
---

# Policies

## Authorize model access in policy classes
Authorize model access with a {Model}Policy class in app/Policies, auto-discovered (no Gate::define, no AuthServiceProvider wiring). Reuse the shared HandlesWorkspaceAuthorization trait for workspace/role checks.

## Editors may delete media files
`MediaAssetPolicy::delete` follows edit rights (Owner, Admin, Editor), not the Owner/Admin delete rule other workspace records use. Owners choose who gets editing rights, and the library shows a file's usages and asks for explicit confirmation before removing it everywhere. Keep the Media Library delete link, picker remove URLs and the delete endpoints on this same policy.
