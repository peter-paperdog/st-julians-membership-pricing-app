import {PaymentRequest} from './models';

/** Always UK time, the club's, whatever the computer's time zone (as the report and the emails). */
const dateTime = new Intl.DateTimeFormat('en-GB', {dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/London'});

export function formatDate(iso: string | null): string {
  return iso ? dateTime.format(new Date(iso)) : '';
}

/** Status label for staff; "creating" past its lock is shown as unconfirmed, because it needs a retry. */
export function statusLabel(r: PaymentRequest): string {
  if (r.status === 'creating') {
    return r.unconfirmed ? 'Needs a retry' : 'Creating…';
  }
  if (r.status === 'paid' && r.refunded_pence > 0) {
    return r.refunded_pence >= r.amount_pence ? 'Refunded' : 'Paid · part refunded';
  }
  if (r.status === 'active' && r.expired) {
    return 'Expired';
  }
  return {active: 'Awaiting payment', failed: 'Link not created', paid: 'Paid', cancelled: 'Cancelled'}[r.status];
}

export function statusClass(r: PaymentRequest): string {
  let modifier: string = r.status;
  if (r.status === 'creating' && r.unconfirmed) {
    modifier = 'unconfirmed';
  } else if (r.status === 'paid' && r.refunded_pence > 0) {
    modifier = r.refunded_pence >= r.amount_pence ? 'refunded' : 'partly-refunded';
  } else if (r.status === 'active' && r.expired) {
    modifier = 'expired';
  }
  return 'stj-badge stj-badge--' + modifier;
}

const EVENT_LABELS: Record<string, string> = {
  created: 'Request created',
  link_created: 'Payment link created',
  create_failed: 'Link creation failed',
  create_unconfirmed: 'Link creation not confirmed by the provider',
  retry: 'Retried',
  replace_failed: 'Could not replace the previous request',
  cancelled: 'Cancelled',
  status_checked: 'Payment status checked',
  paid: 'Paid',
  paid_after_cancel: 'Paid after it was cancelled: check with the member',
  payment_mismatch: 'Payment did not match the amount: check in the provider dashboard',
  duplicate_payment: 'Second payment received: refund one in the provider dashboard',
  deactivate_after_payment_failed: 'Could not deactivate the link after payment',
  email_sent: 'Email sent',
  email_failed: 'Email could not be sent',
  checkout_completed_unpaid: 'Checkout completed, payment still processing',
  mode_mismatch: 'Ignored a provider notice from the wrong mode (test/live)',
  expired: 'Link expired and deactivated',
  expire_failed: 'Could not deactivate the expired link: will try again',
  refunded: 'Refund made',
  refund_failed: 'Refund refused',
  refund_unconfirmed: 'Refund not confirmed by the provider: press Refund again',
  refund_found: 'Refund found at the provider (made in its dashboard)',
  staff_notified: 'Staff emailed about the payment',
  staff_alerted: 'Staff alerted by email',
  staff_notify_failed: 'Staff email could not be sent',
  receipt_sent: 'Receipt emailed to the member',
  receipt_failed: 'Receipt email could not be sent',
  reminder_sent: 'Reminder emailed to the member',
  reminder_failed: 'Reminder email could not be sent',
};

const REFUND_STATUS_LABELS: Record<string, string> = {
  requested: 'In progress',
  unconfirmed: 'Not confirmed',
  pending: 'Pending',
  succeeded: 'Refunded',
  failed: 'Failed',
};

export function refundStatusLabel(status: string): string {
  return REFUND_STATUS_LABELS[status] ?? status;
}

export function pounds(pence: number): string {
  return new Intl.NumberFormat('en-GB', {style: 'currency', currency: 'GBP'}).format(pence / 100);
}

/** "14 days", or "No expiry" for 0. */
export function expiryLabel(days: number): string {
  return days === 0 ? 'No expiry' : `${days} days`;
}

export function eventLabel(event: string): string {
  return EVENT_LABELS[event] ?? event.replace(/_/g, ' ');
}

/** Events that need a person to act on them. */
export function isWarningEvent(event: string): boolean {
  return ['paid_after_cancel', 'payment_mismatch', 'duplicate_payment', 'create_failed', 'replace_failed',
    'email_failed', 'deactivate_after_payment_failed', 'create_unconfirmed', 'mode_mismatch', 'expire_failed', 'refund_failed',
    'refund_unconfirmed', 'staff_notify_failed', 'receipt_failed', 'reminder_failed'].includes(event);
}
