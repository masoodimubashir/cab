import { TripActivePage } from './trip-active.page';

describe('Private ride completion payment', () => {
  let page: TripActivePage;

  beforeEach(() => {
    page = Object.create(TripActivePage.prototype);
    page.trip = { id: 79, status: 'COMPLETED', final_fare: 1000 };
  });

  it('keeps checkout closed until the balance is known', async () => {
    page.paymentDue = null;
    page.payModalOpen = false;
    await page.pay();
    expect(page.payModalOpen).toBeFalse();
  });

  it('shows nothing left to pay for a settled ride', () => {
    page.paymentDue = { amount: 0, payable: false, prepay: false };
    expect(page.canPayNow).toBeFalse();
    expect(page.statusCopy().sub).toContain('Nothing left to pay');
  });

  it('discards a stale booking payment prompt after completion', () => {
    page.paymentDue = { amount: 1000, payable: true, prepay: true };
    expect(page.canPayNow).toBeFalse();
  });

  it('shows the outstanding balance once the driver lets the rider pay online', () => {
    page.paymentDue = { amount: 800, payable: true, prepay: false, cash_to_driver: false };
    expect(page.canPayNow).toBeTrue();
    expect(page.cashToDriver).toBeFalse();
    expect(page.payableAmount).toBe(800);
  });

  it('tells a cash rider to pay the driver, with no Pay now button', () => {
    page.paymentDue = { amount: 1024, payable: false, prepay: false, cash_to_driver: true };
    expect(page.canPayNow).toBeFalse();
    expect(page.cashToDriver).toBeTrue();
    expect(page.statusCopy().sub).toBe('Pay ₹1024 cash to your driver.');
  });

  it('shows the ride as paid once the driver confirms the cash', () => {
    page.paymentDue = { amount: 0, payable: false, prepay: false, cash_to_driver: false };
    expect(page.cashToDriver).toBeFalse();
    expect(page.statusCopy().sub).toContain('Nothing left to pay');
  });
});

describe('Private ride booking payment', () => {
  let page: TripActivePage;

  beforeEach(() => {
    page = Object.create(TripActivePage.prototype);
    page.trip = { id: 80, status: 'PAYMENT_PENDING', final_fare: 1280 };
    page.paymentDue = { amount: 1280, payable: true, prepay: true, cash_to_driver: false };
    page.couponPreview = null;
  });

  it('offers to choose how to pay, with the coupon box', () => {
    expect(page.canPayNow).toBeTrue();
    expect(page.isPrepaying).toBeTrue();
    expect(page.cashToDriver).toBeFalse();
  });

  it('gives the payment sheet the fare before the coupon', () => {
    page.couponPreview = { discount: 100, final_amount: 1180, coupon: { assignment_id: 1, title: 'SAVE100' } };
    expect(page.payableAmount).toBe(1180);
    expect(page.sheetFare).toBe(1280);
  });
});
