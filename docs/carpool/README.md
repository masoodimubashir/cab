# Carpool module

Private car owners publish trips they are already making; riders going the same way ask to join, chat, and pay the driver directly. Drivers pay Dream Cabs a time-based plan to publish. Built by Saqib on `saqib-changes`; everything outside carpool belongs to Mubashir.

**Read next, only if the task needs it:**
- [`DECISIONS.md`](DECISIONS.md): how carpool behaves and why.
- [`ASSUMPTIONS.md`](ASSUMPTIONS.md): defaults that are not confirmed yet, and open questions.
- [`HANDOVER.md`](HANDOVER.md): steps to merge, configure and launch, and what is still open.

## Where the code is

| Part | Path |
|---|---|
| API routes | `backend/routes/carpool.php` (under `/api/carpool`, behind `auth:sanctum`); admin routes: the `admin/carpool` block in `backend/routes/api.php` |
| Logic | `backend/app/Services/Carpool/*`: one service per area (listing, search, request, ride, chat, plan, documents, tracking, admin, presenter) |
| Models | `backend/app/Models/Carpool/*` (tables start with `carpool_`); plans reuse `subscription_plans` (audience `carpool`) and `driver_subscriptions` |
| Settings | `backend/config/carpool.php` (starting values) and `CarpoolSetting` (one row; admins change it in Carpool > Settings) |
| Jobs | `carpool:lifecycle` (hourly), `carpool:prune-chats` (hourly), `carpool:expire-requests` (5 min), `carpool:check-jobs` (30 min) in `routes/console.php`; plan payments ride on `payments:reconcile-pending` |
| Driver app | `driver-mobile/src/app/pages/carpool/` (`signup/` sign-up and plans, `driver/` tabs, publish, carpool page, ride) |
| Rider app | `customer-mobile/src/app/pages/carpool/` (`rider/` search, carpool page, messages) and the carpool panel on `pages/booking/home` |
| Shared by both apps | `carpool.models.ts`, `carpool-api.service.ts`, `carpool-enabled.guard.ts`, `ui/`, `chat/`: these files must stay byte-identical in both apps |
| Admin | `frontend/src/app/admin/carpool/` (Overview, Listings, Reports, People, Plans, Settings) |
| API reference | `backend/openapi.yaml` (tag `Carpool`) |
| Tests | `backend/tests/Feature/Carpool`, `backend/tests/Unit/Carpool`, `*.spec.ts` next to the app and admin files |

## Switches
- `CARPOOL_KILL_SWITCH=true` in `.env`: everything carpool stops (routes 404, jobs skip). This is the emergency off.
- Carpool > Settings > "Carpool enabled": the normal on/off. When it's off, nobody can publish, search or join, and the customer tile is hidden; running carpools and chats carry on. Driver sign-up stays open, so drivers can be approved before launch.
- No other environment variables are needed: every carpool number has a default in `config/carpool.php` and an admin setting.

## Payments
Only drivers pay (for plans); riders pay drivers directly, outside the app. A plan purchase works exactly like a driver wallet top-up:
1. `carpool_plan_orders` row saved first, with the price and days copied.
2. Razorpay order.
3. Settled by any of: the app's verify call, the Razorpay webhook, or the `payments:reconcile-pending` sweeper. The webhook and the sweeper go through `PaymentReconciliationService`.

All three end in `CarpoolPlanService::settle()`, which locks the row: one payment gives exactly one plan.

## Rules for anyone changing carpool (people and AI agents)
1. **Stay inside carpool.** Fixed, shuttle, private rides, fares, dispatch, payouts and payments are Mubashir's: read them, don't change them. Carpool drivers are fenced out of commercial screens with `Driver::commercial()` / `Driver::carpool()`; keep that.
2. **Shared files get carpool-only lines.** A carpool change on a shared screen must leave the commercial view exactly as it was.
3. **No hardcoded numbers.** A new rule gets a `config/carpool.php` starting value and an admin setting (`CarpoolSetting::EDITABLE` and `LIMITS`).
4. **Migrations only add.** Never edit one that is already pushed.
5. **Tests before done.** Write the test first, see it fail. Then run:
   - the carpool suite: `php artisan test tests/Feature/Carpool tests/Unit/Carpool`;
   - the full suite: `php artisan test`. Its failures must be only the 48 old commercial ones (list kept by Saqib);
   - the app specs for the screens you touched.
6. **UI follows Saqib's carpool mockup** (kept outside the repo): copy it exactly, add no extra text or spacing.
7. **No developer tools in git.** The developer hub and test builds live only on Saqib's laptop.

## Run it locally
Backend `php artisan serve` (or the project's usual dev command), apps `npx ng serve` in `driver-mobile` / `customer-mobile`, admin `npx ng serve` in `frontend`. Switch carpool on in Carpool > Settings. Carpool drivers sign up from the driver app by choosing "Private car owner"; an admin approves them in Carpool > People.
