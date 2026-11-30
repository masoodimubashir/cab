import { Component, ElementRef, OnDestroy, ViewChild } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { NavController } from '@ionic/angular';
import { PlacesService } from '../../../core/places.service';
import { CarpoolApiService } from '../carpool-api.service';
import { CarpoolJoinRequest, CarpoolListing } from '../carpool.models';
import { createMap, drawStretch, loadCarpoolMaps, toPath } from './carpool-map';
import { clock } from './carpool-format';

/**
 * W28, driver mockup 7b3: a waiting join request on the map, laid out like the rider sheet (8b).
 * The map shows the rider's stretch of the route; the sheet has the rider, the route card, Message
 * privately, Profile and Report, then Decline and Accept. "Request 1 of N" moves between the
 * requests still waiting on this carpool. Opened from Home, Inbox and the carpool page.
 */
@Component({
  selector: 'app-carpool-request',
  template: `
    <!-- CL-100: laid out exactly as mockup 7b3 (the 8b sheet over a full-screen map) -->
    <ion-content class="cp" [scrollY]="false">
      <div class="rqm-map" #map></div>
      <button class="icon-btn float" aria-label="Back" (click)="back()"><ion-icon name="chevron-back-outline"></ion-icon></button>
      <div class="bsheet" role="dialog" aria-labelledby="rqm-h">
        <div class="grab"></div>
        <div class="center" *ngIf="!loaded && !error" style="padding: 16px 0"><ion-spinner name="crescent"></ion-spinner></div>
        <div class="errbar" role="alert" *ngIf="error">
          <ion-icon name="alert-circle-outline"></ion-icon>
          <span class="grow"><b>Couldn't load this request</b><small>Check your connection.</small></span>
          <button class="d-btn line mini" (click)="load()">Try again</button>
        </div>
        <ng-container *ngIf="loaded && !r && !error">
          <p class="t13 muted" style="text-align: center; margin: 8px 0 14px">{{ answeredAll ? 'No more requests waiting.' : 'This request was already answered.' }}</p>
          <button class="d-btn tall" style="width: 100%" (click)="back()">Back</button>
        </ng-container>
        <ng-container *ngIf="r">
          <div class="rqm-step" *ngIf="list.length > 1">
            <button class="icon-btn" aria-label="Previous request" [disabled]="i === 0" (click)="go(-1)"><ion-icon name="chevron-back-outline"></ion-icon></button>
            <span class="t13">Request {{ i + 1 }} of {{ list.length }}</span>
            <button class="icon-btn" aria-label="Next request" [disabled]="i === list.length - 1" (click)="go(1)"><ion-icon name="chevron-forward-outline"></ion-icon></button>
          </div>
          <div class="who-h">
            <span class="av">{{ r.rider.initials }}</span>
            <div class="grow"><h2 id="rqm-h">{{ r.rider.name }}</h2><p class="st" style="margin-top: 0"><ion-icon name="time-outline"></ion-icon>Wants to join · pickup about {{ at(r.pickup.at) }}</p></div>
          </div>
          <div class="d-card" style="margin-top: 14px; padding: 12px 14px">
            <div class="rt">
              <span class="rail"><i></i><b></b><i class="end"></i></span>
              <span><span class="label">Pickup</span>{{ r.pickup.name }}</span>
              <span><span class="label">Drop</span>{{ r.drop.name }}</span>
            </div>
            <div class="hm-facts" style="border-top: 0; margin-top: 10px; padding-top: 0; margin-bottom: 0">
              <span class="chip"><ion-icon name="people-outline" aria-hidden="true"></ion-icon>{{ seatWord(r.seats) }}</span>
              <span class="chip"><ion-icon name="cash-outline" aria-hidden="true"></ion-icon>{{ r.is_free ? 'Free ride' : '₹' + r.total }}</span>
              <span class="chip" *ngIf="r.pickup.walk_m"><ion-icon name="walk-outline" aria-hidden="true"></ion-icon>{{ r.pickup.walk_m }} m walk</span>
            </div>
          </div>
          <p class="wb-line note" *ngIf="r.pickup_passed_min !== null"><ion-icon name="time-outline" aria-hidden="true"></ion-icon><span>The car {{ r.pickup_passed_min > 0 ? 'passed this pickup about ' + r.pickup_passed_min + ' min ago' : 'is reaching this pickup' }}. You can still accept.</span></p>
          <div class="qa three">
            <button [disabled]="!r.chat_id" (click)="message()"><ion-icon name="chatbubble-outline"></ion-icon>Message privately</button>
            <button (click)="profile()"><ion-icon name="person-outline"></ion-icon>Profile</button>
            <button [disabled]="!r.chat_id" (click)="report()"><ion-icon name="flag-outline"></ion-icon>Report</button>
          </div>
          <p class="req-err" *ngIf="answerError" role="alert">{{ answerError }}</p>
          <div class="row" style="gap: 10px; margin-top: 14px">
            <button class="d-btn line" style="flex: 1; min-height: 48px" [disabled]="answering" (click)="answer(false)">Decline</button>
            <button class="d-btn" style="flex: 1; min-height: 48px" [disabled]="answering" (click)="answer(true)">Accept</button>
          </div>
        </ng-container>
      </div>
    </ion-content>
  `,
  styleUrls: ['./carpool-driver.scss'],
  standalone: false,
})
export class CarpoolRequestPage implements OnDestroy {
  @ViewChild('map') mapEl?: ElementRef<HTMLElement>;
  listing: CarpoolListing | null = null;
  list: CarpoolJoinRequest[] = [];
  i = 0;
  loaded = false;
  error = false;
  answering = false;
  answerError: string | null = null;
  answeredAll = false;
  private listingId = 0;
  private requestId = 0;
  private map: any = null;
  private clear?: () => void;

  constructor(private route: ActivatedRoute, private nav: NavController, private carpool: CarpoolApiService, private places: PlacesService) {}

  get r(): CarpoolJoinRequest | null {
    return this.list[this.i] ?? null;
  }

  ionViewWillEnter(): void {
    this.listingId = Number(this.route.snapshot.paramMap.get('id'));
    this.requestId = Number(this.route.snapshot.paramMap.get('requestId'));
    this.load();
  }

  ngOnDestroy(): void {
    this.clear?.();
  }

  load(): void {
    this.error = false;
    this.carpool.listing(this.listingId).subscribe({
      next: (l) => {
        this.listing = l;
        this.carpool.inbox().subscribe({
          next: (box) => {
            this.list = box.active.find((g) => g.listing.id === this.listingId)?.requests ?? [];
            const at = this.list.findIndex((x) => x.id === this.requestId);
            this.i = at >= 0 ? at : 0;
            if (at < 0 && this.list.length) this.requestId = this.list[0].id;
            this.loaded = true;
            setTimeout(() => this.draw());
          },
          error: () => (this.error = true),
        });
      },
      error: () => (this.error = true),
    });
  }

  go(step: number): void {
    const n = this.i + step;
    if (n < 0 || n >= this.list.length) return;
    this.i = n;
    this.requestId = this.list[n].id;
    this.answerError = null;
    this.draw();
  }

  answer(accept: boolean): void {
    const r = this.r;
    if (!r || this.answering) return;
    this.answering = true;
    this.answerError = null;
    (accept ? this.carpool.acceptRequest(r.id) : this.carpool.declineRequest(r.id)).subscribe({
      next: () => {
        this.answering = false;
        this.list = this.list.filter((x) => x.id !== r.id);
        this.i = Math.min(this.i, Math.max(0, this.list.length - 1));
        this.answeredAll = !this.list.length;
        if (this.r) this.draw();
        else this.clear?.();
      },
      error: (e) => {
        this.answering = false;
        this.answerError = e?.error?.message ?? "Couldn't send your answer. Try again.";
      },
    });
  }

  message(): void {
    if (this.r?.chat_id) void this.nav.navigateForward(`/carpool/chat/${this.r.chat_id}`);
  }

  profile(): void {
    if (this.r) void this.nav.navigateForward(`/carpool/listing/${this.listingId}/rider/${this.r.id}`);
  }

  report(): void {
    if (this.r?.chat_id) void this.nav.navigateForward(`/carpool/chat/${this.r.chat_id}`, { queryParams: { report: 1 } });
  }

  at(d: string): string {
    return clock(d);
  }

  seatWord(n: number): string {
    return `${n} ${n === 1 ? 'seat' : 'seats'}`;
  }

  back(): void {
    void this.nav.back();
  }

  private async draw(): Promise<void> {
    const el = this.mapEl?.nativeElement;
    const r = this.r;
    if (!el || !r || !this.listing) return;
    try {
      await loadCarpoolMaps(this.places);
    } catch {
      return;
    }
    if (!this.map) this.map = createMap(el);
    this.clear?.();
    const sheetH = (document.querySelector('app-carpool-request .bsheet') as HTMLElement | null)?.offsetHeight ?? 0;
    this.clear = drawStretch(this.map, toPath(this.listing.route_polyline), r.pickup, r.drop, { top: 88, right: 48, bottom: sheetH + 48, left: 48 });
  }
}
