import {PaymentRequest} from './models';

const dateTime = new Intl.DateTimeFormat('en-GB', {dateStyle: 'medium', timeStyle: 'short'});

export function formatDate(iso: string | null): string {
  return iso ? dateTime.format(new Date(iso)) : '';
}

/** Status label for staff; "creating" past its lock is shown as unconfirmed, because it needs a retry. */
export function statusLabel(r: PaymentRequest): string {
  if (r.status === 'creating') {
    return r.unconfirmed ? 'Not confirmed' : 'Creating…';
  }
  return {active: 'Awaiting payment', failed: 'Failed', paid: 'Paid', cancelled: 'Cancelled'}[r.status];
}

export function statusClass(r: PaymentRequest): string {
  return 'stj-badge stj-badge--' + (r.status === 'creating' && r.unconfirmed ? 'unconfirmed' : r.status);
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
};

export function eventLabel(event: string): string {
  return EVENT_LABELS[event] ?? event.replace(/_/g, ' ');
}

/** Events that need a person to act on them. */
export function isWarningEvent(event: string): boolean {
  return ['paid_after_cancel', 'payment_mismatch', 'duplicate_payment', 'create_failed', 'replace_failed',
    'email_failed', 'deactivate_after_payment_failed', 'create_unconfirmed', 'mode_mismatch'].includes(event);
}
