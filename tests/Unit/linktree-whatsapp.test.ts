import { describe, expect, it } from 'vitest';
import { buildBookingMessage, nightsBetween, whatsappUrl } from '../../src/features/linktree/whatsappBooking';

const base = { room: 'Double Room', checkin: '2026-12-01', checkout: '2026-12-04', adults: 2, children: 0, name: ' Ana Pérez ', phone: '+51 999 111 222', email: '' };

describe('linktree WhatsApp booking', () => {
  it('counts nights across month ends and rejects bad ranges', () => {
    expect(nightsBetween('2026-12-30', '2027-01-02')).toBe(3);
    expect(nightsBetween('2026-12-04', '2026-12-01')).toBe(0);
    expect(nightsBetween('', '2026-12-01')).toBe(0);
  });

  it('writes every field the guest gave, trimmed, and skips an empty email', () => {
    const msg = buildBookingMessage(base);
    expect(msg).toContain('Room: Double Room');
    expect(msg).toContain('Dates: 2026-12-01 to 2026-12-04 (3 nights)');
    expect(msg).toContain('Guests: 2 adults');
    expect(msg).toContain('Name: Ana Pérez\n');
    expect(msg).not.toContain('Email');
  });

  it('adds children and email, and names no room when none was chosen', () => {
    const msg = buildBookingMessage({ ...base, room: '', adults: 1, children: 1, email: 'ana@example.com' });
    expect(msg).toContain('Room: Any available');
    expect(msg).toContain('Guests: 1 adult, 1 child');
    expect(msg.endsWith('Email: ana@example.com')).toBe(true);
  });

  it('encodes the text for wa.me', () => {
    expect(whatsappUrl('51992559943', 'a b\n&')).toBe('https://wa.me/51992559943?text=a%20b%0A%26');
  });
});
