import { stretchOf } from './carpool-map';

/** W27: the rider's stretch is the part of the route between their pickup and drop. */
describe('rider stretch on the route', () => {
  const path = Array.from({ length: 11 }, (_, i) => ({ lat: 34 + i * 0.01, lng: 74.8 }));

  it('keeps only the route points between the snapped pickup and drop', () => {
    const s = stretchOf(path, { lat: 34.031, lng: 74.801 }, { lat: 34.072, lng: 74.799 });
    expect(s[0].lat).toBeCloseTo(34.031, 4);
    expect(s[0].lng).toBeCloseTo(74.8, 6);
    expect(s[s.length - 1].lat).toBeCloseTo(34.072, 4);
    expect(s.slice(1, -1).map((p) => Math.round(p.lat * 100))).toEqual([3404, 3405, 3406, 3407]);
  });

  it('works when the points come in reverse order', () => {
    const s = stretchOf(path, { lat: 34.072, lng: 74.8 }, { lat: 34.031, lng: 74.8 });
    expect(s[0].lat).toBeLessThan(s[s.length - 1].lat);
  });
});
