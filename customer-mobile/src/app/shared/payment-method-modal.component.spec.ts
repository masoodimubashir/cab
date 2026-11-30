import { PaymentMethodModalComponent } from './payment-method-modal.component';

describe('PaymentMethodModalComponent amounts', () => {
  let sheet: PaymentMethodModalComponent;

  beforeEach(() => {
    sheet = Object.create(PaymentMethodModalComponent.prototype);
    sheet.amount = 1280;
    sheet.discount = 0;
    sheet.hideCash = false;
    sheet.methods = { online: true, gpay: true, cash: true, cash_deposit_percent: 20 } as any;
  });

  it('splits a cash fare into deposit and cash to the driver (Fixed/Shuttle unchanged)', () => {
    expect(sheet.totalAmount).toBe(1280);
    expect(sheet.depositAmount).toBe(256);
    expect(sheet.balanceAmount).toBe(1024);
  });

  it('keeps the deposit on the full fare and takes the coupon off the cash', () => {
    sheet.discount = 100;
    expect(sheet.totalAmount).toBe(1180);
    expect(sheet.depositAmount).toBe(256);
    expect(sheet.balanceAmount).toBe(924);
  });

  it('never asks for a deposit bigger than what is left after the coupon', () => {
    sheet.amount = 100;
    sheet.discount = 90;
    expect(sheet.depositAmount).toBe(10);
    expect(sheet.balanceAmount).toBe(0);
  });
});
