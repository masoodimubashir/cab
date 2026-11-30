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

  it('shows the outstanding balance after a deposit', () => {
    page.paymentDue = { amount: 800, payable: true, prepay: false };
    expect(page.canPayNow).toBeTrue();
    expect(page.payableAmount).toBe(800);
  });
});
