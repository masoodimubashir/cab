import { Component, Input } from '@angular/core';
import { ModalController } from '@ionic/angular';
import { ApiService } from '../../core/api.service';

/** What happened to the cash owed on a cash ride. */
export type CashOutcome = 'pending' | 'received' | 'online';

/**
 * Bottom-sheet modal shown to the driver right after they tap "Complete ride".
 * Reads the breakdown the backend returns from /driver-progress so we don't
 * need a second round-trip. Kept self-contained so we can later reuse it from
 * trip-history without splicing in business logic.
 */
@Component({
  selector: 'app-trip-summary-modal',
  templateUrl: './trip-summary.modal.html',
  styleUrls: ['./trip-summary.modal.scss'],
  standalone: false,
})
export class TripSummaryModal {
  @Input() trip: Record<string, unknown> | null = null;
  @Input() breakdown: Record<string, unknown> | null = null;
  /** Left to collect after the rider's prepayment. 0 on a normal ride. */
  @Input() balanceDue = 0;

  cashOutcome: CashOutcome = 'pending';
  cashBusy = false;
  cashError: string | null = null;

  constructor(private modalCtrl: ModalController, private api: ApiService) {}

  /** Did the ride cost more than the rider already paid? */
  get hasBalance(): boolean {
    return this.balanceDue > 0;
  }

  /** A cash ride with cash still to collect: only the driver can confirm it. */
  get isCashBalance(): boolean {
    return this.hasBalance && this.paymentMethod === 'CASH';
  }

  /** The driver must say what happened to the cash before closing the sheet. */
  get canClose(): boolean {
    return !this.isCashBalance || this.cashOutcome !== 'pending';
  }

  /** Driver has the cash in hand. */
  confirmCashReceived(): void {
    this.sendCashOutcome('cash-received', 'received');
  }

  /** Rider has no cash: let them pay the rest in their app instead. */
  letRiderPayOnline(): void {
    this.sendCashOutcome('cash-pay-online', 'online');
  }

  private sendCashOutcome(path: string, outcome: CashOutcome): void {
    const tripId = this.trip?.['id'];
    if (tripId == null || this.cashBusy) return;
    this.cashBusy = true;
    this.cashError = null;
    this.api.post(`/trips/${tripId}/${path}`, {}).subscribe({
      next: () => {
        this.cashOutcome = outcome;
        this.cashBusy = false;
      },
      error: (err) => {
        this.cashError = err?.error?.message || 'Could not save. Check your connection and try again.';
        this.cashBusy = false;
      },
    });
  }

  get finalFare(): number {
    return Number(this.breakdown?.['final_fare'] ?? this.trip?.['final_fare'] ?? 0);
  }

  get commission(): number {
    return Number(this.breakdown?.['commission_amount'] ?? 0);
  }

  /** What the driver takes home — the fare is the RIDER's number, not theirs. */
  get driverNet(): number {
    const net = this.breakdown?.['driver_net'];
    return net != null ? Number(net) : Math.max(0, this.finalFare - this.commission);
  }

  get tollAmount(): number {
    return Number(this.breakdown?.['toll_amount'] ?? 0);
  }

  get waitingCharge(): number {
    return Number(this.breakdown?.['waiting_charge_amount'] ?? 0);
  }

  get estimatedFare(): number {
    return Number(this.breakdown?.['estimated_fare'] ?? this.trip?.['estimated_fare'] ?? 0);
  }

  get tipAmount(): number {
    return Number(this.breakdown?.['tip_amount'] ?? this.trip?.['tip_amount'] ?? 0);
  }

  get paymentMethod(): string {
    const m = (this.breakdown?.['payment_method'] ?? this.trip?.['payment_method']) as string | undefined;
    return m ? m.toUpperCase() : '—';
  }

  done(): void {
    if (!this.canClose) return;
    void this.modalCtrl.dismiss({ dismissed: true });
  }
}
