import {eventLabel, isWarningEvent, statusClass, statusLabel} from './format';
import {request} from './testing';

describe('format', () => {
  it('labels an unconfirmed request differently from one being created', () => {
    expect(statusLabel(request({status: 'creating', unconfirmed: true}))).not.toBe(statusLabel(request({status: 'creating'})));
    expect(statusClass(request({status: 'creating', unconfirmed: true}))).toContain('unconfirmed');
    expect(statusClass(request({status: 'paid'}))).toBe('stj-badge stj-badge--paid');
  });

  it('labels every event the plugin records', () => {
    for (const e of ['created', 'link_created', 'create_failed', 'create_unconfirmed', 'retry', 'replace_failed', 'cancelled',
      'status_checked', 'paid', 'paid_after_cancel', 'payment_mismatch', 'duplicate_payment', 'deactivate_after_payment_failed',
      'email_sent', 'email_failed', 'checkout_completed_unpaid', 'mode_mismatch', 'expired', 'expire_failed', 'refunded',
      'refund_failed', 'refund_unconfirmed', 'refund_found']) {
      expect(eventLabel(e)).withContext(e).not.toContain('_');
    }
    expect(eventLabel('some_new_event')).toBe('some new event');
  });

  it('shows refunds and expiry in the status', () => {
    expect(statusLabel(request({status: 'paid', amount_pence: 1000, refunded_pence: 1000}))).toBe('Refunded');
    expect(statusLabel(request({status: 'paid', amount_pence: 1000, refunded_pence: 400}))).toContain('part refunded');
    expect(statusClass(request({status: 'paid', amount_pence: 1000, refunded_pence: 400}))).toContain('partly-refunded');
    expect(statusLabel(request({status: 'active', expired: true}))).toBe('Expired');
  });

  it('flags events that need someone to act', () => {
    expect(isWarningEvent('duplicate_payment')).toBeTrue();
    expect(isWarningEvent('mode_mismatch')).toBeTrue();
    expect(isWarningEvent('paid')).toBeFalse();
    expect(isWarningEvent('receipt_failed')).toBeTrue();
    expect(isWarningEvent('reminder_sent')).toBeFalse();
  });
});
