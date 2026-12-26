# SaaS Core — Backend (Laravel API)

Context for Claude (and any developer) working in this repo. Read this before making changes.

## What this project is

SaaS Core is a production-oriented, multi-tenant SaaS platform built by Ashwin as both a real product and a hands-on learning project.

- **This repo:** Laravel REST API (`saas-core`)
- **Sibling repo:** React dashboard (`Ash3131/Saas-dashboard`), which consumes this API
- **Later phase:** React Native mobile app using the same API
- **Long-term goals:** auth, multi-tenancy, RBAC, Redis caching, queues, notifications, real-time (WebSockets / chat), activity logs

**Current focus is the React dashboard.** Backend work should support dashboard features, not become an infrastructure detour.

## Environment

| Item | Value |
|---|---|
| OS / server | Windows + standalone PHP (`C:\php\php84\php.exe`) |
| Local URL | `http://127.0.0.1:8000` (API at `/api/...`) via `php artisan serve --host=127.0.0.1 --port=8000` |
| PHP / Laravel | PHP ^8.3, Laravel ^13 |
| DB | MySQL, database `saas_db` |
| Cache / queue | Redis (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `REDIS_CLIENT=predis`; `predis/predis` installed) |
| Auth | Laravel Sanctum, bearer tokens |
| Debugging | Laravel Telescope |
| Mail | Mailtrap (SMTP) |
| API testing | Postman |
| Branches | Work on `dev`; `main` is the stable branch |

Queue worker must listen on both queues used by notifications:
```
php artisan queue:work --queue=high,default
```

Seed data (`php artisan migrate:fresh --seed`), all passwords `123456`:
- `admin@saas.com`: super_admin, no company
- `admin1@test.com` (Alpha Corp), `admin2@test.com` (Beta Corp): admins, each with 100 users

## Architecture rules (keep these)

```
Route → Controller → Service → Repository (via Interface) → Model / DB
```

| Layer | Responsibility |
|---|---|
| Controller | HTTP only: validate input, call service, return `handleResponse()`. Keep thin. |
| Service | Business logic, orchestration, tenant checks, audit logging, notifications |
| Repository | Database queries and persistence (plus the cache read/write for that data) |
| Interface | Repository contract, bound in `AppServiceProvider` |

- Controllers extend `App\Http\Controllers\API\BaseAPIController`.
- Services return a plain array: `['status' => bool, 'message' => string, 'data' => mixed, 'meta' => ?array, 'code' => int]`.
- `BaseAPIController::handleResponse()` turns that into JSON via `App\Helpers\ApiResponse`:
  ```json
  { "status": true, "message": "...", "data": ..., "meta": ... }
  ```
  Errors: `{ "status": false, "message": "...", "data": null }` with the HTTP code.
- Validation is currently inline in controllers (`$request->validate`). There are no FormRequests or API Resources yet; don't introduce them without discussing.
- **Route convention:** new API routes use **POST**. Existing GET/PUT/DELETE routes stay as they are.
- Reuse logic; don't duplicate it across controllers. Avoid unnecessary abstractions and don't add packages without discussing first.
- Commit style: conventional commits (`feat:`, `fix:`, `refactor:`), one module/concern per commit.

## What's implemented

### Auth (`AuthController` → `AuthService` → `UserRepository`)
- `POST /api/register`: creates a **Company** (from `company_name`, or "<name>'s Company"), the user, assigns the `user` role, returns a token
- `POST /api/login`, `GET /api/profile`, `POST /api/logout` (logout deletes **all** of the user's tokens)
- `login`, `register` and `profile` return `user` with `roles` (role name strings) and `permissions` (flat unique permission name strings) for the dashboard's role-based UI

### Multi-tenancy: shared database, `company_id` column
- `companies` table; `users.company_id` (nullable FK). Super admin has `company_id = null`.
- `App\Models\Scopes\CompanyScope` (global scope on `User`): no auth user → no filter; `super_admin` → no filter; otherwise `where company_id = auth company`.
- `User::booted()` `creating` hook auto-fills `company_id` and `created_by` from the auth user.
- `UserService` company rules: a super admin must send an existing `company_id` when creating a user and can change a non-super-admin user's company on update; admins are forced to their own `company_id` on create and get 403 if they send `company_id` on update; a super admin's own company cannot be changed.
- `UserRepository::update()` sets `company_id` explicitly (it is not mass-fillable) and bumps both the old and new company list versions when a user moves.
- Services also do explicit tenant checks (`isUnauthorizedTenant`) and load records with `withoutGlobalScope(CompanyScope::class)` so they can return 403 instead of 404.
- Note: this is **not** the database-per-tenant approach Ashwin used at Acadle. Don't assume that design here.

### RBAC: custom, no Spatie
- Tables: `roles`, `permissions`, `role_user`, `permission_role`
- Roles: `super_admin` (all), `admin` (view/create/update users), `user` (view_users)
- Permissions: `view_users`, `create_users`, `update_users`, `delete_users`
- `User::hasRole()`, `User::hasPermission()`; middleware alias `permission:<name>` (`App\Http\Middleware\CheckPermission`), registered in `bootstrap/app.php`
- Role assignment (`UserService`): `admin` and `super_admin` can give new/existing users the `admin` or `user` role. `super_admin` cannot be assigned from the dashboard. Nobody can change their own role, `super_admin` accounts cannot have their role changed here, and admins can only manage roles inside their own company. Regular users hitting self-update with `role` get 403.
- Company assignment: super admin picks the company on create (required) and can change it on update for non-super-admin users; admin create silently uses the admin's company.

### Users (`/api/users`, auth:sanctum + permission middleware)
| Method | Route | Permission |
|---|---|---|
| GET | `/users` (search, role, sort_by, sort_order, per_page, page; rows include `roles` names) | view_users |
| GET | `/users/{id}` | view_users |
| POST | `/users/store` (name, email, password, optional `role`: `admin`\|`user` defaults to `user`; `company_id` required for super_admin, ignored for admin) | create_users |
| PUT | `/users/{id}` (name, email, password, optional `role`: `admin`\|`user`; optional `company_id` for super_admin) | update_users |
| DELETE | `/users/{id}` (soft delete) | delete_users |

- `GET /api/companies` (auth:sanctum, super_admin only): returns `[{ id, name }]` ordered by name for the dashboard's company selector; non-super-admins get 403.
- User list caching (`UserRepository::getAll()` + `RefreshUserListCacheJob`) eager-loads `roles`, maps them to name arrays, and supports the `role` filter; the role filter is part of the cache key.
- `UserService::updateUser()` logs a `role` field in activity logs when the role changes (with `name` kept so the log has a label); company changes are logged as `company_id` like any other changed column.

### Audit logs
`activity_logs` table / `ActivityLog` model. `UserService::logActivity()` records created/updated/deleted with old/new values (updates log only changed fields). `company_id` is now stored (the affected user's company, else the actor's). `ActivityLog::actor()` loads the user without `CompanyScope`.
- `GET /api/activity-logs?per_page=&page=&search=&action=&from=YYYY-MM-DD&to=YYYY-MM-DD` (default per_page 8, max 50): `data` = id, action, subject (`User #12`), label (name), actor, created_at; non-super-admins only see their `company_id`. Filters: `action` (`created|updated|deleted`), `search` (old/new values JSON, subject type/id, actor name/email), inclusive `from`/`to` dates on `created_at`.

### Dashboard (added Dec 23)
- `GET /api/dashboard/signups?days=7` (1 to 30): signups per day with zero-filled days; `meta` = days, total. `CompanyScope` and soft deletes apply automatically.

### Notifications
`UserCreatedNotification`: queued (`mail` → `high` queue, `database` → `default`), 3 tries, backoff `[10, 30]`. Sent to the admin who created the user.
- `GET /api/notifications` (paginated, includes `unread_count` in meta)
- `POST /api/notifications-read-all`

### Caching (Redis): `App\Services\Cache\UserCacheService`
- **Versioned list keys per scope:** version key `company:{id}:users:version` or `superadmin:users:version`. Writes (create/update/delete) bump both the company version and the superadmin version; old keys expire on their own.
- List key = `md5(json_encode(sorted filters + company_id + version))`, TTL 3 min.
- **Stale-while-revalidate:** on a cache hit, `RefreshUserListCacheJob` is dispatched (guarded by `Cache::add("refresh_lock:{key}", 30s)`).
- Single user: `company:{id}:user:{userId}` / `superadmin:user:{userId}`, TTL 10 min.
- Hit/miss counters: `metrics:users:{companyId|all}:hit|miss` → `GET /api/cache-metrics`.

## Known issues / tech debt (found during Dec 2026 review)

Fix only when agreed with Ashwin; don't silently rewrite.

1. ✅ FIXED (Dec 23): `company_id` added to `ActivityLog::$fillable` and `logActivity()` uses the subject's company. Audit rows created before this have `company_id = null`, so tenant admins do not see them (super admin does); optionally backfill.
2. ✅ FIXED (Dec 9): repository and job now pass the page explicitly: `paginate($perPage, ['*'], 'page', $filters['page'])`. Still open: the job uses a 10-min TTL while the main path uses 3 min, and it re-queries on every hit (once per 30s lock window).
3. `CheckPermission` lets any request through when route `{id}` equals the user's own id. That allows self-**delete** without `delete_users` (role changes are guarded in `UserService`, not by this middleware).
4. The single-user cache key depends on the *viewer's* scope, so an update or delete by a super admin leaves the company-scoped key stale (and vice versa) for up to 10 min.
5. `getAll()` receives `$request->all()`: unknown params grow the set of cache keys, and `per_page` is unbounded. ✅ FIXED (Dec 10): `sort_by` is whitelisted to `['id','name','email','created_at']` and `sort_order` to asc/desc in repository and job.
   - ✅ Dec 9: default ordering is now `latest()->orderByDesc('id')` (stable tiebreaker for pagination) in repository and job.
6. `hasRole()` / `hasPermission()` hit the DB on every call; `CompanyScope` calls `hasRole()` on every User query.
7. `incrementUserListVersion()` does get+put (not atomic). `Cache::increment` would be safer.
8. Empty `down()` in `add_company_id_to_users` and `add_deleted_at_to_users` migrations.
9. Telescope gate has no emails configured. No real tests yet (only examples). README is the Laravel default.
10. The handoff mentions "ID encoding/decoding helpers", but none exist in this codebase.
11. The two new endpoints (`/activity-logs`, `/dashboard/signups`) are **GET** (convention says new routes use POST), have **no permission middleware** (any authenticated user, including role `user`, can read the company's activity log), and their controllers query models directly instead of going through Service → Repository. Decide: keep GET for read-only endpoints (and update the convention), add a permission such as `view_activity_logs`, and move the queries into a service/repository.

## How to work with Ashwin

- He's an experienced Laravel backend engineer: backend explanations can be concise and technical.
- Explain **why** before introducing a change.
- Review his code and suggest changes rather than replacing it wholesale.
- Don't restart or re-architect; build on what's here.
- Balance: don't spend long stretches on infrastructure at the expense of dashboard features.
