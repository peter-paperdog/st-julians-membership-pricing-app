import {PaymentRequest, PaymentRequestDetail, Preview, StaffConfig} from './models';

/** Puts the boot config AdminPage.php renders into the test page. */
export function installBootConfig(): void {
  document.getElementById('stj-payment-links-config')?.remove();
  const el = document.createElement('script');
  el.id = 'stj-payment-links-config';
  el.type = 'application/json';
  el.textContent = JSON.stringify({restRoot: '/wp-json/stj-payment-links/v1/', nonce: 'nonce-123', clubName: 'St Julians Club'});
  document.body.appendChild(el);
}

export const CONFIG: StaffConfig = {
  club_name: 'St Julians Club',
  provider: {id: 'stripe', label: 'Stripe', mode: 'test'},
  provider_error: null,
  request_types: [
    {id: 'new_membership', label: 'New membership', purpose: '', reference_label: 'Application reference', requires_secretary_approval: true},
    {id: 'booking_deposit', label: 'Booking deposit', purpose: '', reference_label: 'Booking reference', requires_secretary_approval: false},
  ],
  min_amount_pence: 100,
  max_amount_pence: 1000000,
  can_manage: true,
  can_send_email: true,
  can_refund: true,
  refund_reasons: {requested_by_customer: 'Requested by the member', duplicate: 'Duplicate payment', other: 'Other'},
  expiry_options: [7, 14, 30, 90, 0],
  default_expiry_days: 14,
  notifications: {extra_recipients: 0, member_receipts: true, reminder_days_before_expiry: 3, reminder_days_without_expiry: 7},
};

export function request(overrides: Partial<PaymentRequest> = {}): PaymentRequest {
  return {
    id: 1, public_id: 'STJ-261208-ABCDE', request_type: 'booking_deposit', request_type_label: 'Booking deposit',
    reference_label: 'Booking reference', member_reference: 'BK/1', member_name: 'Jane Member', display_name: 'Jane Member',
    amount_pence: 25000, amount_formatted: '£250.00', currency: 'GBP', email: null, status: 'active', unconfirmed: false, provider: 'stripe', provider_mode: 'test',
    payment_url: 'https://example.test/?stj_pay=x', provider_url: 'https://buy.stripe.com/test_x', provider_link_id: 'plink_1',
    provider_payment_ref: null, secretary_approved: false, replaces_id: null, created_by: 'Staff',
    created_at: '2026-12-08T16:28:46+00:00', paid_at: null, cancelled_at: null, last_error: null,
    expires_at: '2026-12-22T16:28:46+00:00', expired: false, refunded_pence: 0, refunded_formatted: '£0.00', refundable_pence: 0,
    remind_at: null, reminded_at: null,
    ...overrides,
  };
}

export function preview(overrides: Partial<Preview> = {}): Preview {
  return {
    request: {
      request_type: 'booking_deposit', request_type_label: 'Booking deposit', reference_label: 'Booking reference',
      member_name: 'Jane Member', member_reference: 'BK/1', amount_pence: 25000, amount_formatted: '£250.00', currency: 'GBP', email: null, secretary_approved: false,
      expires_in_days: 14, expires_at: '2026-12-22T16:28:46+00:00', reminder: false, remind_at: null, fee_basis: null,
    },
    open_requests: [], recently_paid: [], idempotency_key: '0f4a1c9e-1111-4222-8333-944455556666',
    provider: {id: 'stripe', label: 'Stripe', mode: 'test'},
    ...overrides,
  };
}

export function detail(overrides: Partial<PaymentRequestDetail> = {}): PaymentRequestDetail {
  return {...request(), events: [], refunds: [], ...overrides};
}
