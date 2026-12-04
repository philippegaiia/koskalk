---
paths:
  - 'app/Providers/*.php'
  - 'app/Providers/**'
---

# Providers

## Rate-limit routes inline with throttle:count,min
Apply simple rate limits inline per route or group with ->middleware('throttle:count,min'). Register a named RateLimiter::for(...) in a service provider when a route needs composite or user-aware limits a single inline throttle cannot express (the app does this for beta-invite-accept).

## Resolve Vite assets lazily in Filament panel providers
Panel providers register during every artisan command boot (package:discover, queue workers, scheduler). Never call Vite::asset() (or anything reading public/build/manifest.json) eagerly in provider/panel configuration - a fresh Forge release has no built assets yet and every artisan command dies with ViteManifestNotFoundException. Resolve assets lazily instead, e.g. a ->renderHook() closure that builds the <script>/<link> tag at render time. viteTheme() is already lazy; only inline Vite::asset() calls are dangerous. Regression test: tests/Feature/AdminPanelAssetRegistrationTest.php.

## Keep Pulse admin-only and private
`AppServiceProvider` defines the `viewPulse` gate as `is_admin` and resolves Pulse users with no avatar, so the dashboard never sends user email hashes to Gravatar. Do not publish Pulse's dashboard view into `resources/views/vendor`: the user Tailwind bundle scans `resources/views/**` and would pick up the dashboard's classes. Production uses `PULSE_INGEST_DRIVER=redis` with `pulse:work` and `pulse:check` as Forge daemons, restarted by `php artisan pulse:restart` in the deploy script. Pulse caches dashboard card results as `Collection`, `stdClass` and `CarbonImmutable`, so `config/cache.php` `serializable_classes` allows exactly those inert classes; keep every other class refused. Regression test: tests/Feature/PulseDashboardAccessTest.php.
