import { Component, ElementRef, OnDestroy, ViewChild } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { NavController } from '@ionic/angular';
import { ApiService } from '../../../core/api.service';
import { PlacesService } from '../../../core/places.service';
import { CarpoolApiService } from '../carpool-api.service';
import { CarpoolTrackerService } from './carpool-tracker.service';
import { arrivedLine, noShowButton, waitedLine } from './carpool-wait';
import { DriverBanner, driverBanner } from './driver-banner';
import { CarpoolEditInput, CarpoolJoinRequest, CarpoolListing } from '../carpool.models';
import { RouteOption, createMap, drawRoutes, drawStretch, fetchRouteOptions, loadCarpoolMaps, toPath } from './carpool-map';
import { addDays, cancelReasonLabel, clock, daysFromToday, durationLabel, indiaDate, indiaIso, indiaTime, kmLabel, priceLabel, whenLabel } from './carpool-format';

type Mode = 'view' | 'edit' | 'route';
type Sheet = 'cancel' | 'discard' | 'rider' | 'remove' | 'noshow' | null;

interface Draft {
  date: string;
  time: string;
  seats: number;
  free: boolean;
  price: number | null;
  route: RouteOption | null;
}

interface Me {
  driver?: { carpool_vehicle?: { seats: number } | null };
}

/**
 * The carpool page, driver side (mockup 8, 8f to 8k): the carpool before it
 * starts, the ⋯ menu, edit in place, change route, discard, slide to cancel and
 * the failure bar. M4 adds the riders in pickup order, their options sheet
 * (8b: Paid tick, Profile, Remove) and Remove (8d). M6 adds Start ride and
 * Complete ride in the bottom bar, the in-progress and completed states (9,
 * 13b), the rider options on the road (10, 12), No-show (13) and, on its own
 * page, Check code and pick up (11, 11b).
 */
@Component({
  selector: 'app-carpool-listing',
  templateUrl: './carpool-listing.page.html',
  styleUrls: ['./carpool-driver.scss'],
  standalone: false,
})
export class CarpoolListingPage implements OnDestroy {
  @ViewChild('mapEl') mapEl?: ElementRef<HTMLElement>;
  @ViewChild('swipeEl') swipeEl?: ElementRef<HTMLElement>;

  readonly cancelReasons = ['My plans changed', 'Problem with the car', 'Something else'];

  id = 0;
  listing: CarpoolListing | null = null;
  loading = true;
  loadError = false;
  carSeats = 6;
  horizonDays = 30;
  /** The server moves the departure by this much; 10 is only the fallback for the button text. */
  delayMinutes = 10;
  chatDays = 1;

  mode: Mode = 'view';
  menuOpen = false;
  private _sheet: Sheet = null;
  get sheet(): Sheet { return this._sheet; }
  /** W27: the map shows the open rider's stretch while their sheet (or its remove/no-show step) is up. */
  set sheet(v: Sheet) {
    const was = this.stretchOn, wasFull = this.mapFull;
    this._sheet = v;
    if (was !== this.stretchOn || wasFull !== this.mapFull) setTimeout(() => this.drawSaved());
  }
  /** CL-100: as in mockup 8b, 8d, 8g, 10, 12 and 13, a sheet on the carpool page sits over a full-screen map. */
  get mapFull(): boolean {
    return this.mode === 'view' && (this.stretchOn || this._sheet === 'cancel');
  }
  get stretchOn(): boolean {
    return !!this.rider && (this._sheet === 'rider' || this._sheet === 'remove' || this._sheet === 'noshow');
  }

  draft: Draft | null = null;
  saving = false;
  saveError: string | null = null;
  saved = false;

  routes: RouteOption[] = [];
  routeChoice = 0;
  routesLoading = false;
  routesError: string | null = null;

  delaying = false;
  delayMsg: string | null = null;
  delayError: string | null = null;

  reason: number | null = null;
  cancelling = false;
  cancelError: string | null = null;
  cancelled = false;
  swipeX = 0;
  private swipeMax = 0;
  private swipeStart: number | null = null;

  private map: any = null;
  private clearDrawn: (() => void) | null = null;
  private timers: ReturnType<typeof setTimeout>[] = [];
  /** L1.4: the clock for the wait at a pickup, and the reload that brings in arrivals. */
  now = Date.now();
  private rideClock: ReturnType<typeof setInterval> | null = null;

  constructor(
    private route: ActivatedRoute,
    private api: ApiService,
    private carpool: CarpoolApiService,
    private places: PlacesService,
    private nav: NavController,
    public tracker: CarpoolTrackerService,
  ) {}

  ionViewWillEnter(): void {
    this.id = Number(this.route.snapshot.paramMap.get('id'));
    this.load();
    this.startRideClock();
    this.api.get<Me>('/drivers/me').subscribe({ next: (me) => (this.carSeats = me.driver?.carpool_vehicle?.seats ?? 6) });
    this.carpool.config().subscribe((c) => {
      this.horizonDays = c.publish_horizon_days ?? 30;
      this.delayMinutes = c.delay_minutes ?? 10;
      this.chatDays = c.chat_visible_days ?? c.chat_retention_days ?? 1;
    });
  }

  ionViewWillLeave(): void {
    this.stopRideClock();
  }

  /**
   * L1.4 (9b, 10b): while the ride is on the road, ticks every second for the wait timers and reloads
   * the riders every 15 s, so "Arrived · waiting" shows up when the car reaches a pickup.
   */
  startRideClock(): void {
    this.stopRideClock();
    let ticks = 0;
    this.rideClock = setInterval(() => {
      const st = this.listing?.status;
      if (st !== 'in_progress' && st !== 'published') return;
      this.now = Date.now(); // W21: the banner's countdown moves before the ride too
      if (st === 'in_progress' && ++ticks % 15 === 0 && this.mode === 'view' && !this.busy) this.load();
    }, 1000);
  }

  /** W21 (mockup "Ride banner, Driver"): the banner at the top of the page. */
  get banner(): DriverBanner | null {
    if (!this.listing) return null;
    return driverBanner({ listing: this.listing, now: this.now, location: this.locationState, delayMsg: this.delayMsg, delayMinutes: this.delayMinutes, chatDays: this.chatDays });
  }

  private get locationState(): 'sharing' | 'starting' | 'off' | 'none' {
    if (this.listing?.status !== 'in_progress') return 'none';
    if (this.locationOff) return 'off';
    const s = this.tracker.state;
    return s === 'sharing' ? 'sharing' : s === 'starting' ? 'starting' : 'none';
  }

  /** The banner strip's button: +10 min, See the requests, Turn on location, or Complete. */
  bannerAct(): void {
    switch (this.banner?.act) {
      case 'late': this.delay(); break;
      case 'requests': this.tab = 'requests'; break;
      case 'location': void this.turnOnLocation(); break;
      case 'complete': this.completeRide(); break;
      case 'start': this.startRide(); break;
      case 'plans': void this.nav.navigateForward('/carpool-signup/plans'); break;
      case 'documents': void this.nav.navigateForward('/carpool/documents'); break;
      case 'requestsOn': this.turnRequestsOn(); break;
      case 'noshow': {
        const here = this.listing?.riders?.find((r) => r.ride_state === 'waiting' && r.arrived_at);
        if (here) this.openRider(here);
        break;
      }
    }
  }

  /** W35: the "Requests are off" strip turns them back on (the same switch as on Home). */
  private turnRequestsOn(): void {
    this.carpool.setRequests(true).subscribe({ next: () => this.load(), error: () => this.load() });
  }

  get bannerBusy(): boolean {
    return this.delaying || this.completing;
  }

  /** The riders heading: before the ride it carries the seats, price and drive time (W21: no fact boxes). */
  get ridersHeading(): string {
    const l = this.listing;
    if (!l || l.status !== 'published') return 'Riders, in pickup order';
    return `${l.seats_taken} of ${l.seats_total} seats · ${l.is_free ? 'free' : '₹' + l.price_per_seat + ' a seat'} · ${this.drive} drive`;
  }

  /** On the road, the time on the right of a rider row and the word under it (W21). */
  rowTime(r: CarpoolJoinRequest): { time: string; word: string; cls: string } {
    switch (r.ride_state) {
      case 'picked_up': return { time: clock(r.picked_up_at!), word: 'picked up', cls: 'ok' };
      case 'dropped': return { time: clock(r.dropped_at!), word: 'dropped', cls: 'ok' };
      case 'no_show': return { time: '—', word: 'no-show', cls: 'bad' };
    }
    const a = arrivedLine(r, this.now);
    if (a) return { time: a.replace('Arrived · waiting ', ''), word: 'waiting', cls: 'go' };
    return { time: clock(r.pickup.at), word: r === this.nextRider ? 'next' : 'pickup', cls: r === this.nextRider ? 'go' : '' };
  }

  /** "Complete ride unlocks…" only matters once everyone is in the car. */
  get allIn(): boolean {
    const rs = (this.listing?.riders ?? []).filter((r) => r.ride_state !== 'no_show');
    return rs.length > 0 && rs.every((r) => r.ride_state !== 'waiting');
  }

  stopRideClock(): void {
    if (this.rideClock) clearInterval(this.rideClock);
    this.rideClock = null;
  }

  arrivedFor(r: CarpoolJoinRequest): string | null {
    return arrivedLine(r, this.now);
  }

  noShowFor(r: CarpoolJoinRequest): { label: string; open: boolean } {
    return noShowButton(r, this.now);
  }

  waitedFor(r: CarpoolJoinRequest): string | null {
    return waitedLine(r, this.now);
  }

  /** True while an action on a rider is being saved, so a reload doesn't land in the middle of it. */
  private get busy(): boolean {
    return this.noShowing || this.removing || this.dropping;
  }

  ngOnDestroy(): void {
    this.stopRideClock();
    this.timers.forEach(clearTimeout);
    this.clearDrawn?.();
  }

  load(): void {
    this.loading = !this.listing;
    this.loadError = false;
    this.carpool.listing(this.id).subscribe({
      next: (l) => {
        this.listing = l;
        this.loading = false;
        this.now = Date.now();
        if (this.rider) this.rider = l.riders?.find((x) => x.id === this.rider!.id) ?? this.rider; // keep an open sheet current
        void this.tracker.follow(l); // L1.2: share the position while this carpool is on the road
        setTimeout(() => this.drawSaved());
        this.loadRequests(l);
      },
      error: () => {
        this.loading = false;
        this.loadError = true;
      },
    });
  }

  // ── W30/W32: Riders | Requests switch ──

  tab: 'riders' | 'requests' = 'riders';
  /** This carpool's requests waiting for an answer (from the Inbox list). */
  waiting: CarpoolJoinRequest[] = [];

  private loadRequests(l: CarpoolListing): void {
    if (l.status !== 'published' && l.status !== 'in_progress') { this.waiting = []; return; }
    this.carpool.inbox().subscribe({
      next: (box) => { this.waiting = box.active.find((g) => g.listing.id === l.id)?.requests ?? []; },
      error: () => { this.waiting = []; },
    });
  }

  /** Which Requests case the tab shows (mockup 8, 8l, 8m, 8n, 9, 13b). */
  get requestsCase(): 'list' | 'ended' | 'off' | 'full' | 'none' {
    const l = this.listing;
    if (!l || l.status === 'completed' || l.status === 'cancelled') return 'ended';
    if (this.waiting.length) return 'list';
    if (!l.accepting_requests) return 'off';
    if (l.seats_taken >= l.seats_total) return 'full';
    return 'none';
  }

  /**
   * Mockup 8l: "1 seat left. Accepting one fills the carpool and closes the other." The second sentence shows
   * when more than one request waits and accepting one of them would take every seat left.
   */
  get seatsLeftNote(): string {
    const l = this.listing;
    if (!l) return '';
    const left = l.seats_total - l.seats_taken;
    const base = `${this.seatWord(left)} left.`;
    if (this.waiting.length < 2 || !this.waiting.some((r) => r.seats >= left)) return base;
    return `${base} Accepting one fills the carpool and closes the ${this.waiting.length === 2 ? 'other' : 'others'}.`;
  }

  /** W28: a request row opens the request on the map (7b3). */
  openRequestChat(r: CarpoolJoinRequest): void {
    if (this.listing) void this.nav.navigateForward(`/carpool/listing/${this.listing.id}/request/${r.id}`);
  }

  turnRequestsOnFromTab(): void {
    this.turnRequestsOn();
  }

  // ── labels ──

  get when(): string {
    return this.listing ? whenLabel(this.listing.departs_at) : '';
  }

  get statusLabel(): string {
    switch (this.listing?.status) {
      case 'in_progress': return 'In progress';
      case 'completed': return 'Completed';
      case 'cancelled': return 'Cancelled';
      default: return 'Not started';
    }
  }

  /** L1.2 (9b): the header while on the road. */
  get liveLabel(): string {
    return this.tracker.state === 'sharing' ? 'Sharing location' : 'In progress';
  }

  /** L1.2 (9c): location refused or turned off during the ride. Not shown in the browser preview. */
  get locationOff(): boolean {
    return this.listing?.status === 'in_progress' && this.tracker.state === 'off' && this.tracker.offReason !== 'unsupported';
  }

  async turnOnLocation(): Promise<void> {
    await this.tracker.turnOn();
  }

  get cancelLine(): string | null {
    return this.listing?.status === 'cancelled' ? cancelReasonLabel(this.listing) : null;
  }

  get price(): string {
    return this.listing ? priceLabel(this.listing) : '';
  }

  get drive(): string {
    return this.listing ? durationLabel(this.listing.duration_s) : '';
  }

  get riders(): number {
    return this.listing?.seats_taken ?? 0;
  }

  // ── the ride (M6) ──

  /** The next pickup: the first rider still waiting, once the ride is on the road. */
  get nextRider(): CarpoolJoinRequest | null {
    if (this.listing?.status !== 'in_progress') return null;
    return this.listing.riders?.find((r) => r.ride_state === 'waiting') ?? null;
  }

  /** Riders still on this ride, no-shows left out. */
  get activeCount(): number {
    return (this.listing?.riders ?? []).filter((r) => r.ride_state !== 'no_show').length;
  }

  get pickedCount(): number {
    return (this.listing?.riders ?? []).filter((r) => r.ride_state === 'picked_up' || r.ride_state === 'dropped').length;
  }

  /** Planned arrival, moved by how late the ride really started. */
  get arrival(): string {
    const l = this.listing;
    return l?.started_at ? clock(new Date(new Date(l.started_at).getTime() + l.duration_s * 1000)) : '';
  }

  get ranRange(): string {
    const l = this.listing;
    return l?.started_at && l.completed_at ? `${clock(l.started_at)}–${clock(l.completed_at)}` : '';
  }

  /** The planned distance; there is no live tracking in v1. */
  get km(): string {
    return this.listing ? kmLabel(this.listing.distance_m) : '';
  }

  get showDock(): boolean {
    const l = this.listing;
    return !!l && (l.status === 'published' || l.status === 'in_progress' || (l.status === 'completed' && !!l.group_chat_id));
  }

  starting = false;
  completing = false;
  dropping = false;
  noShowing = false;
  noShown = false;
  rideError: string | null = null;
  rideErrorTitle = '';
  private rideRetry: 'start' | 'complete' | null = null;

  startRide(): void {
    if (!this.listing || this.starting) return;
    this.starting = true;
    this.rideError = null;
    this.rideRetry = 'start';
    this.carpool.startRide(this.id).subscribe({
      next: () => {
        this.starting = false;
        this.load();
      },
      error: (err) => {
        this.starting = false;
        this.rideErrorTitle = "Couldn't start the ride";
        this.rideError = this.message(err, 'No connection. Riders weren\'t told.');
      },
    });
  }

  completeRide(): void {
    if (!this.listing || this.completing) return;
    this.completing = true;
    this.rideError = null;
    this.rideRetry = 'complete';
    this.carpool.completeRide(this.id).subscribe({
      next: () => {
        this.completing = false;
        this.load();
      },
      error: (err) => {
        this.completing = false;
        this.rideErrorTitle = "Couldn't complete the ride";
        this.rideError = this.message(err, 'No connection.');
      },
    });
  }

  retryRide(): void {
    if (this.rideRetry === 'start') this.startRide();
    else if (this.rideRetry === 'complete') this.completeRide();
  }

  openGroup(): void {
    if (this.listing?.group_chat_id) void this.nav.navigateForward(`/carpool/chat/${this.listing.group_chat_id}`);
  }

  /** "Check code and pick up" opens the code screen (mockup 11). */
  goPickup(r: CarpoolJoinRequest): void {
    this.sheet = null;
    void this.nav.navigateForward(`/carpool/listing/${this.id}/pickup/${r.id}`);
  }

  markDropped(r: CarpoolJoinRequest): void {
    if (this.dropping) return;
    this.dropping = true;
    this.riderError = null;
    this.carpool.markDropped(r.id).subscribe({
      next: () => {
        this.dropping = false;
        this.sheet = null;
        this.load();
      },
      error: (err) => {
        this.dropping = false;
        this.riderError = this.message(err, 'No connection.');
      },
    });
  }

  confirmNoShow(): void {
    const r = this.rider;
    if (!r || this.noShowing) return;
    this.noShowing = true;
    this.riderError = null;
    this.carpool.markNoShow(r.id).subscribe({
      next: () => {
        this.noShowing = false;
        this.noShown = true;
        this.later(() => {
          this.sheet = null;
          this.noShown = false;
          this.load();
        }, 1600);
      },
      error: (err) => {
        this.noShowing = false;
        this.riderError = this.message(err, 'No connection.');
      },
    });
  }

  // ── map ──

  private async drawSaved(): Promise<void> {
    const el = this.mapEl?.nativeElement;
    if (!el || !this.listing) return;
    try {
      await loadCarpoolMaps(this.places);
    } catch {
      return;
    }
    if (!this.map) this.map = createMap(el);
    this.clearDrawn?.();
    const path = this.mode === 'route'
      ? null
      : this.draft?.route?.path ?? toPath(this.listing.route_polyline);
    const r = this.rider;
    // Over a full-screen map the sheet hides the bottom: fit the drawing into the part above it.
    const sheetH = this.mapFull ? (document.querySelector('app-carpool-listing .bsheet') as HTMLElement | null)?.offsetHeight ?? 0 : 0;
    const pad = (n: number) => (sheetH ? { top: n + 40, right: n, bottom: sheetH + n, left: n } : n);
    if (path && this.stretchOn && r) this.clearDrawn = drawStretch(this.map, path, r.pickup, r.drop, pad(48));
    else if (path) this.clearDrawn = drawRoutes(this.map, [path], 0, undefined, pad(28));
    else this.clearDrawn = drawRoutes(this.map, this.routes.map((r) => r.path), this.routeChoice, (i) => this.pickRoute(i));
  }

  // ── menu, back ──

  // ── riders (M4: mockup 8, 8b, 8d) ──

  rider: CarpoolJoinRequest | null = null;
  removing = false;
  removed = false;
  riderError: string | null = null;
  readonly clock = clock;

  seatWord(n: number): string {
    return `${n} ${n === 1 ? 'seat' : 'seats'}`;
  }

  openRider(r: CarpoolJoinRequest): void {
    this.rider = r;
    this.riderError = null;
    this.removed = false;
    this.noShown = false;
    this.sheet = 'rider';
  }

  /** The private Paid tick: a reminder for the driver only. */
  togglePaid(r: CarpoolJoinRequest): void {
    const paid = !r.paid_marked;
    r.paid_marked = paid;
    this.carpool.markPaid(r.id, paid).subscribe({
      error: () => {
        r.paid_marked = !paid;
        this.riderError = "Couldn't save the Paid tick. Check your connection.";
      },
    });
  }

  confirmRemove(): void {
    const r = this.rider;
    if (!r || this.removing) return;
    this.removing = true;
    this.riderError = null;
    this.carpool.removeRider(r.id).subscribe({
      next: () => {
        this.removing = false;
        this.removed = true;
        this.later(() => {
          this.sheet = null;
          this.load();
        }, 1600);
      },
      error: (err) => {
        this.removing = false;
        this.riderError = this.message(err, 'No connection.');
      },
    });
  }

  /** Message privately, or Report (opens the private chat with the report sheet up). */
  messageRider(r: CarpoolJoinRequest, report = false): void {
    if (!r.chat_id) return;
    this.sheet = null;
    void this.nav.navigateForward(`/carpool/chat/${r.chat_id}`, report ? { queryParams: { report: 1 } } : undefined);
  }

  openRiderProfile(r: CarpoolJoinRequest): void {
    this.sheet = null;
    void this.nav.navigateForward(`/carpool/listing/${this.id}/rider/${r.id}`);
  }

  toggleMenu(): void {
    this.menuOpen = !this.menuOpen;
  }

  back(): void {
    if (this.mode === 'edit') {
      this.discard();
      return;
    }
    if (this.mode === 'route') {
      this.closeRoutes();
      return;
    }
    void this.nav.navigateBack('/carpool/carpools');
  }

  // ── +10 min delay ──

  delay(): void {
    if (!this.listing || this.delaying) return;
    this.delaying = true;
    this.delayError = null;
    this.delayMsg = null;
    this.carpool.delayListing(this.listing.id).subscribe({
      next: (l) => {
        this.listing = l;
        this.delaying = false;
        this.delayMsg = `Moved to ${clock(l.departs_at)}.`;
        this.later(() => (this.delayMsg = null), 3000);
      },
      error: (err) => {
        this.delaying = false;
        this.delayError = this.message(err, 'No connection.');
      },
    });
  }

  // ── edit (8h) ──

  startEdit(): void {
    const l = this.listing;
    this.menuOpen = false;
    if (!l?.can_edit) return;
    const at = new Date(l.departs_at);
    this.draft = { date: indiaDate(at), time: indiaTime(at), seats: l.seats_total, free: l.is_free, price: l.is_free ? null : l.price_per_seat, route: null };
    this.saveError = null;
    this.saved = false;
    this.mode = 'edit';
  }

  get seatsMin(): number {
    return Math.max(1, this.listing?.seats_taken ?? 0);
  }

  get seatsHint(): string {
    const taken = this.listing?.seats_taken ?? 0;
    return taken ? `${taken} ${taken === 1 ? 'seat is' : 'seats are'} taken, so not below ${taken}` : `Your car has ${this.carSeats}`;
  }

  get draftWhen(): string {
    return this.draft ? whenLabel(indiaIso(this.draft.date, this.draft.time)) : '';
  }

  get draftLocal(): string {
    return this.draft ? `${this.draft.date}T${this.draft.time}` : '';
  }

  get minLocal(): string {
    const now = new Date();
    return `${indiaDate(now)}T${indiaTime(now)}`;
  }

  get maxLocal(): string {
    return `${addDays(indiaDate(), this.horizonDays)}T23:59`;
  }

  pickWhen(value: string): void {
    const m = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/.exec(value ?? '');
    if (!m || !this.draft) return;
    if (daysFromToday(m[1]) < 0 || daysFromToday(m[1]) > this.horizonDays) return;
    this.draft.date = m[1];
    this.draft.time = m[2];
  }

  onPrice(value: string): void {
    if (!this.draft) return;
    const n = parseInt(value.replace(/\D/g, ''), 10);
    this.draft.price = Number.isFinite(n) ? n : null;
  }

  get draftError(): string | null {
    const d = this.draft;
    if (!d) return null;
    if (d.date === indiaDate() && d.time <= indiaTime(new Date())) return 'Pick a time that is still to come.';
    if (!d.free && (!d.price || d.price < 1)) return 'Set a price per seat, or turn on Free ride.';
    return null;
  }

  /** Only what changed, so nothing else is touched and riders hear only real changes. */
  private changes(): CarpoolEditInput {
    const l = this.listing;
    const d = this.draft;
    if (!l || !d) return {};
    const out: CarpoolEditInput = {};
    const at = new Date(l.departs_at);
    if (d.date !== indiaDate(at) || d.time !== indiaTime(at)) out.departs_at = indiaIso(d.date, d.time);
    if (d.seats !== l.seats_total) out.seats = d.seats;
    if (d.free !== l.is_free) out.is_free = d.free;
    if (!d.free && d.price !== (l.is_free ? null : l.price_per_seat)) {
      out.price_per_seat = d.price;
      out.is_free = false;
    }
    if (d.route) {
      const r = d.route;
      out.route = { polyline: r.polyline, distance_m: r.distance_m, duration_s: r.duration_s, summary: r.summary };
    }
    return out;
  }

  get dirty(): boolean {
    return Object.keys(this.changes()).length > 0;
  }

  save(): void {
    if (!this.listing || this.saving || this.draftError) return;
    const changes = this.changes();
    if (!Object.keys(changes).length) {
      this.endEdit();
      return;
    }
    this.saving = true;
    this.saveError = null;
    this.carpool.editListing(this.listing.id, changes).subscribe({
      next: (l) => {
        this.listing = l;
        this.saving = false;
        this.saved = true;
        this.later(() => this.endEdit(), 2000);
      },
      error: (err) => {
        this.saving = false;
        this.saveError = this.message(err, 'No connection.');
      },
    });
  }

  discard(): void {
    if (this.saving || this.saved) return;
    if (this.dirty) this.sheet = 'discard';
    else this.endEdit();
  }

  confirmDiscard(): void {
    this.sheet = null;
    this.endEdit();
  }

  private endEdit(): void {
    this.mode = 'view';
    this.draft = null;
    this.saved = false;
    this.saveError = null;
    setTimeout(() => this.drawSaved());
  }

  get riderNote(): string {
    const n = this.riders;
    return n ? 'Pickups stay as they are. Riders are told what you change.' : 'Riders who join later see the new details.';
  }

  get savedText(): string {
    return this.riders ? 'Saved. Riders were told what changed.' : 'Saved.';
  }

  get failNote(): string {
    return this.riders ? "Riders weren't told." : 'Nothing was changed.';
  }

  // ── change route (8i) ──

  async openRoutes(): Promise<void> {
    if (!this.listing) return;
    this.mode = 'route';
    this.routesError = null;
    this.routesLoading = true;
    try {
      await loadCarpoolMaps(this.places);
      this.routes = await fetchRouteOptions(this.listing.start, this.listing.end);
      const current = this.draft?.route?.summary ?? this.listing.route_summary;
      const at = this.routes.findIndex((r) => r.summary === current);
      this.routeChoice = at >= 0 ? at : 0;
    } catch {
      this.routes = [];
      this.routesError = "Couldn't find routes. Check your connection and try again.";
    } finally {
      this.routesLoading = false;
      setTimeout(() => this.drawSaved());
    }
  }

  pickRoute(i: number): void {
    this.routeChoice = i;
    this.drawSaved();
  }

  routeNote(r: RouteOption): string {
    const fastest = this.routes.every((o) => o.duration_s >= r.duration_s);
    return `${kmLabel(r.distance_m)}${fastest && this.routes.length > 1 ? ', fastest' : ''}`;
  }

  dur(s: number): string {
    return durationLabel(s);
  }

  useRoute(): void {
    const r = this.routes[this.routeChoice];
    if (r && this.draft) {
      this.draft.route = r.summary === this.listing?.route_summary && r.distance_m === this.listing?.distance_m ? null : r;
    }
    this.closeRoutes();
  }

  closeRoutes(): void {
    this.mode = 'edit';
    setTimeout(() => this.drawSaved());
  }

  get draftRouteLine(): string {
    const r = this.draft?.route;
    return r ? `${r.summary ?? 'New route'}, ${kmLabel(r.distance_m)}, ${durationLabel(r.duration_s)}` : '';
  }

  // ── cancel (8g) ──

  openCancel(): void {
    this.menuOpen = false;
    this.reason = null;
    this.cancelError = null;
    this.swipeX = 0;
    this.sheet = 'cancel';
  }

  closeSheet(): void {
    if (this.cancelling || this.cancelled) return;
    this.sheet = null;
  }

  swipeDown(ev: PointerEvent): void {
    if (this.cancelling || this.cancelled) return;
    const el = this.swipeEl?.nativeElement;
    if (!el) return;
    this.swipeMax = el.clientWidth - 56;
    this.swipeStart = ev.clientX - this.swipeX;
    (ev.target as HTMLElement).setPointerCapture?.(ev.pointerId);
  }

  swipeMove(ev: PointerEvent): void {
    if (this.swipeStart === null) return;
    this.swipeX = Math.max(0, Math.min(this.swipeMax, ev.clientX - this.swipeStart));
  }

  swipeUp(): void {
    if (this.swipeStart === null) return;
    this.swipeStart = null;
    if (this.swipeMax > 0 && this.swipeX >= this.swipeMax * 0.92) {
      this.swipeX = this.swipeMax;
      this.confirmCancel();
    } else {
      this.swipeX = 0;
    }
  }

  /** Keyboard: End or Enter on the focused slider does the same as sliding all the way. */
  swipeKey(ev: KeyboardEvent): void {
    if (ev.key === 'End' || ev.key === 'Enter') {
      ev.preventDefault();
      const el = this.swipeEl?.nativeElement;
      this.swipeX = el ? el.clientWidth - 56 : 0;
      this.confirmCancel();
    }
  }

  get swipePercent(): number {
    return this.swipeMax ? Math.round((this.swipeX / this.swipeMax) * 100) : 0;
  }

  private confirmCancel(): void {
    if (!this.listing || this.cancelling) return;
    this.cancelling = true;
    this.cancelError = null;
    const note = this.reason !== null ? this.cancelReasons[this.reason] : null;
    this.carpool.cancelListing(this.listing.id, note).subscribe({
      next: (l) => {
        this.listing = l;
        void this.tracker.follow(l);
        this.cancelling = false;
        this.cancelled = true;
        this.later(() => {
          this.sheet = null;
          void this.nav.navigateRoot('/carpool/carpools', { state: { filter: 'past' } });
        }, 1600);
      },
      error: (err) => {
        this.cancelling = false;
        this.swipeX = 0;
        this.cancelError = this.message(err, 'No connection.');
      },
    });
  }

  get cancelText(): string {
    // Mockup 8g: "Sana, Aamir and Tariq are told."
    const names = (this.listing?.riders ?? []).map((r) => r.rider.first_name);
    if (!this.riders || !names.length) return "Nobody has joined yet. The carpool is removed from search, and this can't be undone.";
    const who = names.length === 1 ? names[0] : names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1];
    return `${who} ${names.length === 1 ? 'is' : 'are'} told.`;
  }

  // ── helpers ──

  private message(err: any, offline: string): string {
    const errors = err?.error?.errors ?? {};
    const first = Object.values(errors)[0] as string[] | undefined;
    return first?.[0] ?? (err?.status === 0 ? offline : 'Something went wrong.');
  }

  private later(fn: () => void, ms: number): void {
    this.timers.push(setTimeout(fn, ms));
  }
}
