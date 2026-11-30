import { of, throwError } from 'rxjs';
import { TripSummaryModal } from './trip-summary.modal';

describe('TripSummaryModal cash collection', () => {
  let api: jasmine.SpyObj<{ post: (url: string, body: unknown) => unknown }>;
  let modalCtrl: jasmine.SpyObj<{ dismiss: (data?: unknown) => Promise<boolean> }>;
  let modal: TripSummaryModal;

  beforeEach(() => {
    api = jasmine.createSpyObj('ApiService', ['post']);
    modalCtrl = jasmine.createSpyObj('ModalController', ['dismiss']);
    modalCtrl.dismiss.and.returnValue(Promise.resolve(true));
    modal = new TripSummaryModal(modalCtrl as any, api as any);
    modal.trip = { id: 42, payment_method: 'cash' };
    modal.breakdown = { payment_method: 'cash', final_fare: 1280 };
    modal.balanceDue = 1024;
  });

  it('asks the driver to collect the cash and will not close until they answer', () => {
    expect(modal.isCashBalance).toBeTrue();
    expect(modal.canClose).toBeFalse();
    modal.done();
    expect(modalCtrl.dismiss).not.toHaveBeenCalled();
  });

  it('records "Cash received" and then lets the driver close', () => {
    api.post.and.returnValue(of({ payment: { status: 'SUCCESS' } }));
    modal.confirmCashReceived();
    expect(api.post).toHaveBeenCalledWith('/trips/42/cash-received', {});
    expect(modal.cashOutcome).toBe('received');
    expect(modal.canClose).toBeTrue();
  });

  it('lets the rider pay online instead', () => {
    api.post.and.returnValue(of({}));
    modal.letRiderPayOnline();
    expect(api.post).toHaveBeenCalledWith('/trips/42/cash-pay-online', {});
    expect(modal.cashOutcome).toBe('online');
  });

  it('keeps the choice open when saving fails', () => {
    api.post.and.returnValue(throwError(() => ({ error: { message: 'Offline' } })));
    modal.confirmCashReceived();
    expect(modal.cashOutcome).toBe('pending');
    expect(modal.cashError).toBe('Offline');
    expect(modal.canClose).toBeFalse();
  });

  it('does not ask about cash on an online ride', () => {
    modal.trip = { id: 43, payment_method: 'razorpay' };
    modal.breakdown = { payment_method: 'razorpay' };
    expect(modal.isCashBalance).toBeFalse();
    expect(modal.canClose).toBeTrue();
  });
});
