import { CarpoolListing } from '../carpool.models';
import { RideBanner, RideRing } from '../ui/carpool-ride-banner.component';
import { clock, whenLabel } from './carpool-format';

/** What the strip's button does on the driver page. */
export type DriverBannerAct = 'late' | 'requests' | 'requestsOn' | 'location' | 'complete' | 'start' | 'noshow' | 'plans' | 'documents';
export interface DriverBanner extends RideBanner { act?: DriverBannerAct; }

export interface DriverBannerInput {
  listing: CarpoolListing;
  now: number;
  /** The phone's location sharing (L1.2): sharing, starting (Android asking), off, or none (not on the road / browser). */
  location: 'sharing' | 'starting' | 'off' | 'none';
  /** "Moved to 8:40 AM." for a few seconds after +10 min. */
  delayMsg: string | null;
  delayMinutes: number;
  /** Client item 3: days people see a finished chat's messages (admin setting chat_visible_days). */
  chatDays: number;
}

const MIN = 60000;

/** "2:40" for minutes and seconds. */
function mss(ms: number): string {
  const s = Math.max(0, Math.floor(ms / 1000));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** A countdown ring: minutes within the hour (filling as it nears), else hours. */
function countdown(ms: number): RideRing {
  const m = Math.max(0, Math.ceil(ms / MIN));
  if (m < 60) return { kind: 'num', text: String(m), unit: 'min', fill: 1 - m / 60 };
  return { kind: 'num', text: `${Math.floor(m / 60)}h`, unit: 'to go', fill: 0.05 };
}

const requestsNote = (n: number) => `${n} join request${n === 1 ? '' : 's'}`;

/**
 * W21 ride banner, driver (mockup "Ride banner, Driver", W33 to W36): one shape in every state:
 * chip and ring, time, route, one status line, one strip (a white button when it can be tapped, an
 * outlined tag when it only shows a value), and a quiet seats and price line at the bottom.
 * Nothing repeats what the ring or the bottom line already says.
 */
export function driverBanner(i: DriverBannerInput): DriverBanner {
  const l = i.listing;
  const base = {
    title: whenLabel(l.departs_at),
    route: `${l.start.name} to ${l.end.name}`,
    foot: { seats: `${l.seats_taken} of ${l.seats_total} seats`, price: l.is_free ? 'Free' : `₹${l.price_per_seat}` },
  };
  const riders = l.riders ?? [];
  const dep = Date.parse(l.departs_at);

  if (l.status === 'published') {
    const up = { ...base, tone: 'wait' as const, chip: 'Upcoming' };
    if (i.now > dep) {
      return { ...up, tone: 'rare', line: `It's ${clock(new Date(i.now))} and the ride hasn't started`, note: 'Cancelled tonight if not started', action: 'Start', act: 'start', ring: { kind: 'icon', icon: 'time-outline' } };
    }
    const opens = Date.parse(l.start_opens_at);
    const ring = l.can_start ? countdown(dep - i.now) : countdown(opens - i.now);
    const late: Partial<DriverBanner> = l.can_edit
      ? { note: i.delayMsg ?? 'Running late?', action: `+${i.delayMinutes} min`, act: 'late' }
      : { note: 'Riders see this carpool' };
    const strip: Partial<DriverBanner> = l.pending_count
      ? { note: requestsNote(l.pending_count), action: 'See', act: 'requests' }
      : late;
    if (!l.accepting_requests) {
      return { ...up, tone: 'rare', line: 'Requests are off', note: "Riders can't ask to join", action: 'Turn on', act: 'requestsOn', ring };
    }
    if (l.can_start) return { ...up, line: 'Start ride is open', ...strip, ring };
    if (!l.seats_taken) return { ...up, line: 'No riders yet', ...(l.pending_count ? strip : { note: 'Taking join requests' }), ring };
    if (l.seats_taken >= l.seats_total) return { ...up, line: 'Full', ...strip, ring };
    return { ...up, line: `Start ride opens at ${clock(l.start_opens_at)}`, ...strip, ring };
  }

  if (l.status === 'in_progress') {
    const live = { ...base, tone: 'go' as const, chip: 'Live', live: true };
    const active = riders.filter((r) => r.ride_state !== 'no_show');
    const picked = active.filter((r) => r.ride_state === 'picked_up' || r.ride_state === 'dropped').length;
    const dropped = active.filter((r) => r.ride_state === 'dropped').length;
    if (!active.length) {
      return { ...live, tone: 'rare', line: 'No riders on this ride', note: 'Complete it when you arrive', ...(l.can_complete ? { action: 'Complete', act: 'complete' as const } : {}), ring: { kind: 'icon', icon: 'car-outline' } };
    }
    if (l.can_complete) {
      return { ...live, line: 'Everyone is dropped', note: 'Ready to complete', action: 'Complete', act: 'complete', ring: { kind: 'num', text: `${dropped}/${active.length}`, unit: 'dropped', fill: 1 } };
    }
    const strip: Partial<DriverBanner> = i.location === 'off'
      ? { note: 'Location is off', action: 'Turn on', act: 'location' }
      : l.pending_count
        ? { note: `${requestsNote(l.pending_count)} on the way`, action: 'See', act: 'requests' }
        : i.location === 'starting'
          ? { note: 'Turning on location sharing…' }
          : i.location === 'sharing'
            ? { note: 'Sharing your location' }
            : { note: 'Location is not shared from this device' };
    const pickedRing: RideRing = { kind: 'num', text: `${picked}/${active.length}`, unit: 'picked up', fill: picked / active.length };

    const here = riders.find((r) => r.ride_state === 'waiting' && r.arrived_at);
    if (here) {
      const waited = i.now - Date.parse(here.arrived_at!);
      const opensAt = here.no_show_opens_at ? Date.parse(here.no_show_opens_at) : null;
      const open = !opensAt || i.now >= opensAt;
      const span = opensAt ? opensAt - Date.parse(here.arrived_at!) : 0;
      const wait: Partial<DriverBanner> = open
        ? { note: `${here.rider.first_name} hasn't turned up`, action: 'No-show', act: 'noshow' }
        : { note: 'No-show opens in', tag: mss(opensAt! - i.now + 999) };
      return {
        ...live, line: `Waiting for ${here.rider.first_name} at ${here.pickup.name}`,
        ...(i.location === 'off' ? strip : wait),
        ring: { kind: 'num', text: mss(waited), unit: 'waiting', fill: span > 0 ? Math.min(1, waited / span) : 1 },
      };
    }
    const next = riders.find((r) => r.ride_state === 'waiting');
    if (next) {
      return { ...live, line: `Next pickup: ${next.rider.first_name}, about ${clock(next.pickup.at)}`, ...strip, ring: pickedRing };
    }
    const drop = [...riders].filter((r) => r.ride_state === 'picked_up').sort((a, b) => Date.parse(a.drop.at) - Date.parse(b.drop.at))[0];
    return {
      ...live, line: drop ? `Next drop: ${drop.rider.first_name} at ${drop.drop.name}, about ${clock(drop.drop.at)}` : 'On the road',
      ...strip, ring: pickedRing,
    };
  }

  const chats = (): Partial<DriverBanner> => l.chats_deleted
    ? { note: 'The chats were deleted' }
    : { note: `Messages show for ${i.chatDays} ${i.chatDays === 1 ? 'day' : 'days'} after the trip` };

  if (l.status === 'completed') {
    const fin = { ...base, tone: 'done' as const, chip: 'Completed', ring: { kind: 'done', icon: 'checkmark' } as RideRing };
    const total = riders.length;
    const rode = !l.riders_rode ? 'Nobody rode' : `${l.riders_rode} of ${total} rider${total === 1 ? '' : 's'} rode`;
    const by = l.completed_by as string | null;
    if (by === 'auto') return { ...fin, line: 'Completed by itself', ...chats() };
    if (by === 'admin') return { ...fin, line: 'Ended by Dream Cabs', ...chats() };
    if (!l.riders_rode) return { ...fin, line: rode, note: "It doesn't count as a ride" };
    return { ...fin, line: rode, ...chats() };
  }

  // cancelled
  const off = { ...base, tone: 'over' as const, chip: 'Cancelled' };
  const broken = (icon: string): RideRing => ({ kind: 'broken', icon });
  switch (l.cancel_reason) {
    case 'admin': return { ...off, line: 'Cancelled by Dream Cabs', note: 'Riders were told', ring: broken('close') };
    case 'plan_ended': return { ...off, line: 'Your plan ended', note: 'Buy a plan to publish again', action: 'Plans', act: 'plans', ring: broken('card-outline') };
    case 'documents': return { ...off, line: 'A document had expired', note: 'Renew it to publish', action: 'Renew', act: 'documents', ring: broken('document-text-outline') };
    case 'missed_departure': return { ...off, line: "It wasn't started", note: 'Cancelled at the end of the day', ring: broken('calendar-outline') };
    default:
      return l.cancel_note
        ? { ...off, line: 'Cancelled by you', note: `Reason: ${l.cancel_note.charAt(0).toLowerCase()}${l.cancel_note.slice(1)}`, ring: broken('close') }
        : { ...off, line: 'Cancelled by you', note: 'Riders were told', ring: broken('close') };
  }
}
