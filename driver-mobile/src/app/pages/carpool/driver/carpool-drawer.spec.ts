import { of } from 'rxjs';
import { CarpoolListingPage } from './carpool-listing.page';

/** CL-100: the carpool page's sheets as in mockup 8b, 8d and 8g. */
describe('carpool page sheets (driver, CL-100)', () => {
  const rider = (id: number, first_name: string) => ({ id, rider: { first_name, name: first_name }, ride_state: 'waiting', seats: 1, pickup: { name: 'Rajbagh' }, drop: { name: 'Nigeen' } });
  const page = (riders: any[]) => {
    const carpool = { listing: () => of({}), inbox: () => of({ active: [], past: [], count: 0 }) };
    const p = new CarpoolListingPage({ snapshot: { paramMap: { get: () => '7' } } } as any, {} as any, carpool as any, {} as any, {} as any, { state: 'idle' } as any);
    p.listing = { id: 7, status: 'published', seats_taken: riders.length, riders } as any;
    return p;
  };

  it('Cancel names the riders who are told (8g)', () => {
    expect(page([rider(1, 'Sana'), rider(2, 'Aamir'), rider(3, 'Tariq')]).cancelText).toBe('Sana, Aamir and Tariq are told.');
    expect(page([rider(1, 'Sana')]).cancelText).toBe('Sana is told.');
    expect(page([]).cancelText).toContain('Nobody has joined yet.');
  });

  it('a rider, remove or cancel sheet sits over a full-screen map; none, no map change', () => {
    const p = page([rider(1, 'Sana')]);
    expect(p.mapFull).toBeFalse();
    p.rider = p.listing!.riders![0] as any;
    p.sheet = 'rider';
    expect(p.mapFull).toBeTrue();
    p.sheet = 'remove';
    expect(p.mapFull).toBeTrue();
    p.sheet = null;
    expect(p.mapFull).toBeFalse();
    p.sheet = 'cancel';
    expect(p.mapFull).toBeTrue();
    p.mode = 'edit';
    expect(p.mapFull).toBeFalse();
  });
});
