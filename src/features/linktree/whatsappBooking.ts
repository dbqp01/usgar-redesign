// Quick booking on /linktree: the form's data becomes a WhatsApp message to the desk.
// No API call and no hold: the desk confirms availability and the rate by hand.

export interface QuickBooking {
  room: string; // room name as shown to the guest, '' = no preference
  checkin: string; // YYYY-MM-DD
  checkout: string; // YYYY-MM-DD
  adults: number;
  children: number;
  name: string;
  phone: string;
  email: string; // optional, '' = not given
}

/** Nights between two YYYY-MM-DD dates; 0 when the range is invalid. */
export function nightsBetween(checkin: string, checkout: string): number {
  const a = Date.parse(checkin + 'T00:00:00Z');
  const b = Date.parse(checkout + 'T00:00:00Z');
  if (Number.isNaN(a) || Number.isNaN(b)) return 0;
  return Math.max(0, Math.round((b - a) / 86_400_000));
}

export function buildBookingMessage(d: QuickBooking): string {
  const nights = nightsBetween(d.checkin, d.checkout);
  const guests = `${d.adults} adult${d.adults === 1 ? '' : 's'}` +
    (d.children > 0 ? `, ${d.children} child${d.children === 1 ? '' : 'ren'}` : '');
  return [
    `Hello, I'd like to book a room at Usgar.`,
    `Room: ${d.room || 'Any available'}`,
    `Dates: ${d.checkin} to ${d.checkout} (${nights} night${nights === 1 ? '' : 's'})`,
    `Guests: ${guests}`,
    `Name: ${d.name.trim()}`,
    `Phone: ${d.phone.trim()}`,
    ...(d.email.trim() ? [`Email: ${d.email.trim()}`] : []),
  ].join('\n');
}

export function whatsappUrl(number: string, text: string): string {
  return `https://wa.me/${number}?text=${encodeURIComponent(text)}`;
}
