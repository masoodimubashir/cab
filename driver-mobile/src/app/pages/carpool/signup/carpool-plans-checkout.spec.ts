import { of } from 'rxjs';
import { CarpoolPlansPage } from './carpool-plans.page';

/** Plan checkout is not UPI only: Razorpay shows every method the account has on (CL-068). */
describe('Carpool plan checkout', () => {
  let opened: any;
  const plan = { id: 3, title: 'Week', amount: 199, days_count: 7 } as any;
  const toast = { create: () => Promise.resolve({ present: () => Promise.resolve() }) };

  beforeEach(() => {
    opened = null;
    (window as any).Razorpay = function (this: any, options: any) {
      opened = options;
      this.open = () => undefined;
    };
  });

  afterEach(() => delete (window as any).Razorpay);

  it('opens checkout for the order with no payment method limit', () => {
    const order = { order_id: 'order_1', amount_paise: 19900, amount: 199, currency: 'INR', key_id: 'rzp_test_x', plan_id: 3, plan_title: 'Week' };
    const carpool = { createPlanOrder: jasmine.createSpy().and.returnValue(of(order)) };
    const page = new CarpoolPlansPage(carpool as any, toast as any, {} as any);
    page.buy(plan);
    expect(opened).withContext('checkout opened').not.toBeNull();
    expect(opened.order_id).toBe('order_1');
    expect(opened.amount).toBe(19900);
    expect(opened.method).toBeUndefined();
  });
});
