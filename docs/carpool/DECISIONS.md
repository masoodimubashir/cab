# Carpool decisions

The settled rules, short. Each line: the decision, and the reason when it isn't obvious. Unconfirmed defaults are in `ASSUMPTIONS.md`. Change a line here when a decision changes; don't add history.

## Who and money
- **Who can drive:** private car owners only (the RC must show a private car). Commercial drivers can't carpool. Every carpool driver is checked by hand before approval.
- **Sign-up:** profile photo; car make, model, colour, unique plate, seats 1 to 6; car photo; licence, RC, insurance with expiry date, and one ID (masked Aadhaar).
- **Driver plans:**
  - A plan is needed to publish, with no free trial.
  - Plans are bought by days, with no commission and no auto-renew.
  - One plan can wait to start after the running one.
- **Riders pay the driver directly.** The platform never collects, sets, caps or negotiates the price: fixed price per seat or Free. The driver's private "Paid" tick is only a reminder for the driver.
- **Plan payments copy the driver wallet top-up:** order saved first, then the app, Razorpay webhook and sweeper all settle it. No new payment mechanisms. Captured money always gives a plan (starting after the last one).
- **Plan ends on day D:** carpools on D and D+1 continue (grace days are an admin setting, default 1). Later ones are cancelled with the reason shown, and riders are told.

## Publishing and finding
- **Publishing is 4 steps:** places → route (one of up to 3 Google routes, saved so riders cost no map calls) → when, seats, price → check.
- **Publishing rules:**
  - Publishing is allowed up to the admin horizon (default 30 days).
  - There's no minimum time before departure.
  - Seats can only go lower than the car's.
  - Drivers can't add stops.
- **Edit:** time, seats, price and route can change, but not start or destination (that's a new carpool). Riders are told; nobody re-confirms. Edit, delay and cancel work without a plan and while carpool is switched off.
- **Search:** along the whole saved route; a carpool matches if it passes within the search distance (admin setting) of both places, pickup before drop. Full carpools show but can't be asked.
- **Requests:**
  - A rider asks for one or more seats in one request.
  - Pickup and drop are snapped to the route.
  - The pickup can move later in chat (the driver approves); the drop is fixed.
  - The same price per seat applies to any part of the route.
- **Suggested carpools on the rider Home:**
  - Carpools whose route passes near the rider; if none, the soonest in the rider's city.
  - How near, how soon and how many are admin settings.
- **The driver has one "Requests on/off" switch** for all their carpools.

## Joining, the ride and safety
- **Join requests:**
  - A request opens a private driver–rider chat, and the request is that chat's first message.
  - The driver answers on the request page or in the chat.
  - The group chat starts at the first Accept.
  - Waiting requests expire after an admin time.
- **Rider code:**
  - Each accepted request gets a 4-digit code.
  - The driver checks it at that rider's pickup, after Start ride.
  - The code is mandatory, with no bypass; wrong tries lock it for a while (admin settings).
- **The ride:**
  - Start ride (opens a set time before departure).
  - Riders listed in pickup order.
  - Each rider gets pick up, drop, no-show or remove.
  - Complete when everyone is dropped or a no-show.
  - Not started by the end of the departure day (or the next day, an admin setting): cancelled.
  - Started but not completed: completed automatically after the admin hours.
- **Live location:**
  - The driver's phone sends its position about every 5 s on the road.
  - Riders on the carpool see the car until they are dropped.
  - No-show unlocks after arrival plus a wait (admin settings).
  - The rider's own location is never shared.
- **Chat:**
  - One group chat per carpool, plus a private chat between the driver and each rider. Riders can't message each other.
  - Banned-word filter (admin list, max 500 words).
  - Messages are visible for some days after the trip, and kept a little longer for admins (both admin settings, default 1 day).
- **Reports and bans:**
  - A report keeps a copy of the reported message, so it survives chat deletion.
  - Admins pause people (applies in every city; the phone number is remembered hashed) and choose whether to cancel their upcoming carpools.
  - Ratings are one-way: riders rate drivers.
- **Rider photo:** optional and asked once at the first join (client request). The code confirms the rider.
- **Expired documents:**
  - Insurance with an "Expiry date" label blocks publishing after its last valid day.
  - Upcoming carpools after that day are cancelled.
  - The driver renews in the app; an admin approves, or allows until a date.
  - Warnings start an admin number of days before.
- **Deleting a user anonymises their carpool records** ("Deleted user") instead of deleting them. Bought plans and carpool cities can't be deleted from the shared screens.

## Admin
- **Carpool has its own admin group:** Overview, Listings, Reports, People, Plans, Settings. Plans live on Carpool > Plans, not the shared Subscriptions screen.
- **Settings:**
  - Every number is a setting, with a range, a default and a plain-words "i" explanation.
  - Saving is protected against two admins saving at once (the save is refused if someone saved in between).
  - Changing settings needs the extra `carpool_settings` permission.
- **City managers** see and act only in their cities. Every admin action is logged (`carpool_admin_actions`).
- **Dashboard and Analytics driver counts stay commercial;** carpool numbers live in the carpool pages.
- **Admin pages are desktop only.**
