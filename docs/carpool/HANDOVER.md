# Carpool handover

State on 2026-11-30: carpool v1 is built and pushed on `saqib-changes`. Not yet on `master` or live. This page lists what has to happen to ship it, and what is left.

## 1. Merge into dev-mubashir
1. `git fetch origin` then `git merge origin/saqib-changes` (`dev-mubashir` up to `770df01` is already inside, so this should be clean).
2. `cd backend` then `php artisan migrate`. Carpool migrations only add tables and columns; the newest are:
   - `carpool_settings` rule columns;
   - `carpool_riders`;
   - `carpool_plan_orders`.
3. Run `php artisan test`. The only failures should be the 48 old commercial tests that failed before carpool started (missing `max_seats_per_booking`, older reservation rules).
4. Run the app and admin specs (`npx ng test --watch=false`). One known failure: customer `AppComponent should create the app`, because `app.component.spec.ts` needs `provideHttpClient()` and `provideHttpClientTesting()` in its providers. It fails on `master` too.

## 2. Configure (live `.env` and dashboards)
- Razorpay (already used by the existing code): `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`. The dashboard webhook goes to `/api/payments/webhook/razorpay` with `payment.captured` and `payment.failed`.
- Carpool needs **no new variables**. Suggested for the first deploy: `CARPOOL_KILL_SWITCH=true`, then remove it when carpool should go live.
- The scheduler must run (`schedule:run` every minute): carpool's jobs and `payments:reconcile-pending` depend on it.
- Apps: the existing `environment.ts` values (API URL, Google Maps key) are enough; carpool reads nothing new.

## 3. Before switching carpool on (live data)
1. In Documents Catalog, create the carpool documents (Applies to = Carpool):
   - driving licence;
   - RC;
   - insurance, with a required date label named **"Expiry date"** (this switches the expiry rules on);
   - ID.
2. In Carpool > Plans, create the real plans per city.
3. Look over Carpool > Settings. The starting values are in `config/carpool.php`.
4. Get the privacy sentence on carpool location approved and add it to `/privacy`.
5. Make sure no test data reaches live: no demo plans or drivers, and no test numbers `99900xxxxx`.
6. Then switch "Carpool enabled" on in Carpool > Settings (and remove the kill switch).

## 4. Still open
| Item | Owner |
|---|---|
| Admin Payments tab and plan receipt (waits for the GST question in `ASSUMPTIONS.md`) | Saqib |
| A few carpool sheets still to be measured against the mockup | Saqib |
| Phone checks: live location with two phones, offline behaviour, a real plan purchase with a Razorpay test card | Saqib |
| Customer `AppComponent` test setup (section 1) | Mubashir |
| Admin: admin token expiry and login rate limit; commercial plans list not limited to a manager's cities; Money Ledger in UTC days; two Analytics counts include carpool drivers | Mubashir |
| His driver page "Upload on behalf" resets a carpool driver to pending (carpool admins use Carpool > People instead) | Mubashir |
| Reverb on live (carpool chat polls today; push would be faster) and the Play Console "foreground service: location" declaration for live location | Mubashir |

## 5. Known limits (accepted for v1)
- **Chat and the ride page poll** (every 4 s and 15 s) instead of live sockets.
- **Push notifications are untested for carpool.** They're off on Saqib's laptop on purpose.
- **Nothing has been checked on iOS.**
- **Deleting an account** anonymises carpool records, but chat and report text stays until its retention runs out.
- **`carpool:heartbeat` exists but nothing schedules it or alerts on it.** Add monitoring if wanted.
