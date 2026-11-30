import { CarpoolRide, CarpoolRidePosition } from '../carpool.models';
import { RideBanner, RideRing } from '../ui/carpool-ride-banner.component';

/** What the strip's button does on the rider page (W35). */
export type RiderBannerAct = 'chat' | 'rate' | 'search';
export interface RiderBanner extends RideBanner { act?: RiderBannerAct; }
import { clock, seatWord, titleWhen } from './rider-format';
import { liveHead } from './rider-live';

export interface RiderBannerInput {
  ride: CarpoolRide;
  view: 'open' | 'sent' | 'accepted' | 'started' | 'ended';
  now: number;
  /** L1.3: the car's newest position while the ride is on the road. */
  live: CarpoolRidePosition | null;
  /** How many seats the search asked for (open page). */
  searchSeats: number;
  /** The search's places, for the open page; null when the page was opened from a link. */
  from: string | null;
  to: string | null;
  /** Client item 3: days people see a finished chat's messages (admin setting chat_visible_days). */
  chatDays: number;
}

const MIN = 60000;

function countdown(ms: number): RideRing {
  const m = Math.max(0, Math.ceil(ms / MIN));
  if (m < 60) return { kind: 'num', text: String(m), unit: 'min', fill: 1 - m / 60 };
  return { kind: 'num', text: `${Math.floor(m / 60)}h`, unit: 'to go', fill: 0.05 };
}

/** Minutes to somewhere, as a ring that fills as it gets close (30 minutes or more is empty). */
const minutesRing = (m: number): RideRing => ({ kind: 'num', text: String(Math.max(0, m)), unit: 'min', fill: 1 - Math.min(30, Math.max(0, m)) / 30 });
const broken = (icon: string): RideRing => ({ kind: 'broken', icon });
/** The ended-banner note: how long the chat's messages stay readable (admin setting). */
const chatsNote = (days: number): string => `Messages show for ${days} ${days === 1 ? 'day' : 'days'} after the trip`;
const SEARCH = { note: 'Find another carpool', action: 'Search', act: 'search' as const };

/**
 * W21 (mockup "Ride banner, Rider", W35/W36): which banner the rider's carpool page shows. One shape:
 * chip and ring, time, route, one status line, one strip (a button when it can be tapped, a value tag
 * otherwise). Nothing repeats the ring.
 */
export function riderBanner(i: RiderBannerInput): RiderBanner {
  const r = i.ride;
  const m = r.my_request;
  const first = r.driver.first_name;
  const CHATS = chatsNote(i.chatDays);
  const title = titleWhen(r.departs_at);
  const dep = Date.parse(r.departs_at);

  if (i.view === 'open') {
    const route = `${i.from && i.to ? `${i.from} to ${i.to}` : `${r.start.name} to ${r.end.name}`} · ${first}'s carpool`;
    const base = { title, route };
    if (r.banned) return { ...base, tone: 'over', chip: 'Paused', line: "You can't join carpools right now", note: 'After a report', ring: { kind: 'icon', icon: 'lock-closed-outline' } };
    switch (r.blocked) {
      case 'full': return { ...base, tone: 'over', chip: 'Full', line: 'Every seat is taken', note: 'A seat opens if someone leaves', ring: { kind: 'num', text: '0', unit: 'seats left', fill: 0 } };
      case 'seats': return { ...base, tone: 'rare', chip: 'Open', line: `Not enough seats for ${i.searchSeats}`, note: 'Ask for fewer seats', action: 'Change', act: 'search', ring: { kind: 'num', text: String(r.seats_free), unit: 'seats left', fill: r.seats_free / r.seats_total } };
      case 'off': return { ...base, tone: 'rare', chip: 'Open', line: 'Not taking requests right now', ...SEARCH, ring: { kind: 'icon', icon: 'lock-closed-outline' } };
      case 'own': return { ...base, tone: 'rare', chip: 'Your carpool', line: 'This is your own carpool', note: 'Manage it in the driver app', ring: { kind: 'icon', icon: 'car-outline' } };
      case 'ended': return { ...base, tone: 'over', chip: 'Ended', line: 'This carpool has ended', ...SEARCH, ring: broken('calendar-outline') };
    }
    const price = r.is_free ? 'Free ride' : `₹${r.price_per_seat} a seat`;
    if (r.status === 'in_progress') {
      const mins = r.on_road?.minutes_to_pickup;
      const left = `Left at ${clock(r.on_road?.started_at ?? r.departs_at)}`;
      if (mins == null) return { ...base, tone: 'go', chip: 'On the road', live: true, line: 'Already on the road', note: left, tag: price, ring: { kind: 'icon', icon: 'car-outline' } };
      if (mins < 0) return { ...base, tone: 'go', chip: 'On the road', live: true, line: 'It has probably passed your pickup', note: 'Ask before you request', ring: { kind: 'icon', icon: 'car-outline' } };
      return { ...base, tone: 'go', chip: 'On the road', live: true, line: mins < 1 ? 'It is at your pickup now' : 'On the way to your pickup', note: left, tag: price, ring: minutesRing(mins) };
    }
    return {
      ...base, tone: 'wait', chip: 'Open', line: price,
      note: i.from && i.to ? `Paid to ${first} directly` : 'Search with your own pickup and drop to ask',
      ring: { kind: 'num', text: String(r.seats_free), unit: 'seats left', fill: r.seats_total ? r.seats_free / r.seats_total : 0 },
    };
  }

  const base = { title, route: `${m?.pickup.name ?? r.start.name} to ${m?.drop.name ?? r.end.name} · with ${first}` };
  const money = m ? (m.is_free ? 'free ride' : `₹${m.total}`) : '';
  const change: Partial<RideBanner> = r.changed && (i.view === 'sent' || i.view === 'accepted')
    ? r.changed.kind === 'route'
      ? { note: 'Route changed. Check your pickup.', noteIcon: 'map-outline' }
      : { note: r.changed.was_at ? `Time changed from ${clock(r.changed.was_at)}.` : 'Time changed.', noteIcon: 'time-outline' }
    : {};

  if (i.view === 'sent') {
    const sent = { ...base, tone: 'wait' as const, chip: 'Request sent', ring: { kind: 'icon', icon: 'time-outline' } as RideRing };
    if (m?.on_road) return { ...sent, line: `${first} has left and is on the road`, note: 'Your request is still waiting', ...change };
    return { ...sent, line: `Waiting for ${first} to answer`, note: m ? seatWord(m.seats) : 'Questions? Ask in chat', tag: m ? money : undefined, ...(m?.chat_id ? { action: 'Chat', act: 'chat' as const, tag: undefined, note: 'Questions? Ask in chat' } : {}), ...change };
  }

  if (i.view === 'accepted') {
    const acc = { ...base, tone: 'go' as const, chip: 'Accepted' };
    if (i.now > dep && r.status === 'published') {
      return { ...acc, line: `${first} hasn't started yet`, note: `It was due at ${clock(r.departs_at)}`, ...(m?.chat_id ? { action: 'Message', act: 'chat' as const } : {}), ...change, ring: { kind: 'icon', icon: 'time-outline' } };
    }
    const soon = dep - i.now < 60 * MIN;
    const strip: Partial<RiderBanner> = soon && m?.code
      ? { note: `Your code for ${first}`, tag: m.code }
      : m ? { note: `${seatWord(m.seats)} · ${m.is_free ? 'free ride' : `paid to ${first}`}`, tag: m.is_free ? undefined : `₹${m.total}` } : { note: 'Accepted' };
    return { ...acc, line: m ? `Pickup about ${clock(m.pickup.at)}` : 'Accepted', ...strip, ...change, ring: countdown(dep - i.now) };
  }

  if (i.view === 'started') {
    const live = { ...base, tone: 'go' as const, chip: 'Live', live: true };
    const h = liveHead(i.live, first, m?.drop.name ?? '');
    const p = i.live;
    if (h && p) {
      const ring: RideRing = p.stale || p.minutes === null || p.metres === null
        ? { kind: 'icon', icon: 'alert-circle-outline' }
        : p.target !== 'drop' && p.metres < 100 ? { kind: 'icon', icon: 'car-outline' } : minutesRing(p.minutes);
      return { ...live, line: h.text, note: h.small || 'On the road', ring };
    }
    const plan = m?.ride;
    if (!plan) return { ...live, line: `${first} is on the way`, note: 'From the plan', ring: { kind: 'icon', icon: 'car-outline' } };
    if (plan.picked_up) {
      return { ...live, line: `You're on your way to ${m!.drop.name}`, note: 'From the plan', tag: `Drop ${clock(plan.drop_at)}`, ring: minutesRing(Math.ceil((Date.parse(plan.drop_at) - i.now) / MIN)) };
    }
    if (plan.minutes_away < 1) return { ...live, line: `${first} should be at your pickup`, note: 'From the plan', ring: { kind: 'icon', icon: 'car-outline' } };
    return { ...live, line: `${first} is on the way to your pickup`, note: 'From the plan', ring: minutesRing(plan.minutes_away) };
  }

  // ended
  const over = { ...base, tone: 'over' as const };
  switch (m?.state) {
    case 'completed':
      return {
        ...base, tone: 'done', chip: 'Completed', line: m.dropped_at ? `Dropped at ${m.drop.name} at ${clock(m.dropped_at)}` : `Dropped at ${m.drop.name}`,
        ...(m.can_rate ? { note: 'How was the ride?', action: 'Rate', act: 'rate' as const } : { note: `${seatWord(m.seats)} · ${m.is_free ? 'free ride' : `paid to ${first}`}`, tag: m.is_free ? undefined : `₹${m.total}` }), ring: { kind: 'done', icon: 'location' },
      };
    case 'cancelled':
      if (r.cancel_reason === 'plan_ended') return { ...over, chip: 'Cancelled', line: "Cancelled: the driver's plan has ended", note: CHATS, ring: broken('card-outline') };
      if (r.cancel_reason === 'admin') return { ...over, chip: 'Cancelled', line: 'Cancelled by Dream Cabs', note: CHATS, ring: broken('close') };
      if (r.cancel_reason === 'missed_departure') return { ...over, chip: 'Cancelled', line: "Cancelled: it wasn't started", note: CHATS, ring: broken('calendar-outline') };
      return r.cancel_note
        ? { ...over, chip: 'Cancelled', line: `Cancelled by ${first}`, note: `Reason: ${r.cancel_note.charAt(0).toLowerCase()}${r.cancel_note.slice(1)}`, ring: broken('close') }
        : { ...over, chip: 'Cancelled', line: `Cancelled by ${first}`, note: CHATS, ring: broken('close') };
    case 'declined': return { ...over, chip: 'Declined', line: `${first} couldn't take this request`, note: CHATS, ring: broken('close') };
    case 'removed': return { ...over, chip: 'Removed', line: `${first} removed you from this carpool`, note: CHATS, ring: broken('person-remove-outline') };
    case 'filled': return { ...over, chip: 'Full', line: `It filled up before ${first} answered`, note: CHATS, ring: broken('people-outline') };
    case 'left': return { ...over, chip: 'You left', line: 'You left this carpool', note: `${first} was told`, ring: broken('walk-outline') };
    case 'withdrawn': return { ...over, chip: 'Withdrawn', line: 'You cancelled this request', note: CHATS, ring: broken('close') };
    case 'no_show': return { ...over, chip: 'No-show', line: 'Marked as a no-show', note: `${first} waited at ${m.pickup.name}`, ring: broken('time-outline') };
    case 'ended': {
      const why = m.closed_reason as string | null;
      if (why === 'not_confirmed') return { ...over, chip: 'Ended', line: 'The ride ended without a pickup check', note: 'Support can sort it out', ring: broken('help-circle-outline') };
      if (why === 'admin') return { ...over, chip: 'Removed', line: 'Dream Cabs closed this request', note: 'Support can explain', ring: broken('person-remove-outline') };
      if (r.status === 'cancelled') {
        // A waiting request closes as "ended" when the carpool is cancelled: say it was cancelled, and by whom.
        const by = r.cancel_reason === 'admin' ? 'Cancelled by Dream Cabs'
          : r.cancel_reason === 'plan_ended' ? "Cancelled: the driver's plan has ended"
            : r.cancel_reason === 'missed_departure' ? "Cancelled: it wasn't started" : `Cancelled by ${first}`;
        return { ...over, chip: 'Cancelled', line: by, note: 'Your request was still waiting', ring: broken('close') };
      }
      return { ...over, chip: 'Ended', line: `It ended before ${first} answered`, note: CHATS, ring: broken('calendar-outline') };
    }
    default:
      return { ...over, chip: 'Ended', line: 'This carpool has ended', note: CHATS, ring: broken('calendar-outline') };
  }
}
