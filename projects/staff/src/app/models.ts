/** Shapes returned by the plugin's REST API (namespace stj-payment-links/v1). */

export type RequestStatus = 'creating' | 'active' | 'failed' | 'paid' | 'cancelled';

export interface RequestTypeInfo {
  id: string;
  label: string;
  purpose: string;
  reference_label: string;
  requires_secretary_approval: boolean;
}

export interface ProviderInfo {
  id: string;
  label: string;
  mode: 'test' | 'live';
}

export interface StaffConfig {
  club_name: string;
  provider: ProviderInfo | null;
  provider_error: string | null;
  request_types: RequestTypeInfo[];
  min_amount_pence: number;
  max_amount_pence: number;
  can_manage: boolean;
  can_send_email: boolean;
  can_refund: boolean;
  refund_reasons: Record<string, string>;
  /** Days a new link stays payable; 0 = no expiry. */
  expiry_options: number[];
  default_expiry_days: number;
  notifications: {
    /** Club addresses (wp-config) that get payment emails besides the request's creator. */
    extra_recipients: number;
    member_receipts: boolean;
    reminder_days_before_expiry: number;
    reminder_days_without_expiry: number;
  };
}

export interface PaymentRequest {
  id: number;
  public_id: string;
  request_type: string;
  request_type_label: string;
  reference_label: string;
  /** Optional membership number or booking reference ('' when none). */
  member_reference: string;
  /** Who is paying ('' on requests made before names were recorded). */
  member_name: string;
  /** The name, or the reference for older requests without one. */
  display_name: string;
  amount_pence: number;
  amount_formatted: string;
  currency: string;
  email: string | null;
  status: RequestStatus;
  unconfirmed: boolean;
  provider: string;
  provider_mode: string;
  payment_url: string | null;
  provider_url: string | null;
  provider_link_id: string | null;
  provider_payment_ref: string | null;
  secretary_approved: boolean;
  replaces_id: number | null;
  created_by: string | null;
  created_at: string | null;
  paid_at: string | null;
  cancelled_at: string | null;
  expires_at: string | null;
  expired: boolean;
  refunded_pence: number;
  refunded_formatted: string;
  refundable_pence: number;
  remind_at: string | null;
  reminded_at: string | null;
  last_error: string | null;
}

export type RefundStatus = 'requested' | 'unconfirmed' | 'pending' | 'succeeded' | 'failed';

export interface Refund {
  id: number;
  amount_pence: number;
  amount_formatted: string;
  reason: string;
  note: string | null;
  status: RefundStatus;
  provider_refund_id: string | null;
  created_by: string | null;
  created_at: string;
  last_error: string | null;
}

export interface RefundForm {
  amount: string;
  reason: string;
  note: string;
}

export interface RequestEvent {
  event: string;
  user: string | null;
  details: Record<string, unknown> | null;
  created_at: string;
}

export interface PaymentRequestDetail extends PaymentRequest {
  events: RequestEvent[];
  refunds: Refund[];
  email_subject?: string;
  email_text?: string;
}

export interface RequestList {
  items: PaymentRequest[];
  total: number;
  page: number;
  per_page: number;
}

export interface RequestForm {
  request_type: string;
  member_name: string;
  member_reference: string;
  amount: string;
  email: string;
  secretary_approved: boolean;
  expires_in_days: number;
  reminder: boolean;
  /** Set when the amount came from the fee calculator: what it is made of. */
  fee_basis?: string;
}

export interface Preview {
  request: {
    request_type: string;
    request_type_label: string;
    reference_label: string;
    member_name: string;
    member_reference: string;
    amount_pence: number;
    amount_formatted: string;
    currency: string;
    email: string | null;
    secretary_approved: boolean;
    expires_in_days: number;
    expires_at: string | null;
    reminder: boolean;
    remind_at: string | null;
    fee_basis: string | null;
  };
  open_requests: PaymentRequest[];
  recently_paid: PaymentRequest[];
  idempotency_key: string;
  provider: ProviderInfo | null;
}

export interface ReportRow {
  request_type?: string;
  label?: string;
  payments: number;
  received_pence: number;
  refunds: number;
  refunded_pence: number;
  net_pence: number;
  outstanding: number;
  outstanding_pence: number;
}

export interface ReportSummary {
  from: string;
  to: string;
  mode: 'live' | 'test';
  rows: ReportRow[];
  total: ReportRow;
  /** The period's payments and refunds, oldest first (refunds negative). */
  transactions: ReportTransaction[];
}

export interface ReportTransaction {
  at: string;
  kind: 'Payment' | 'Refund';
  request_id: number;
  public_id: string;
  type: string;
  name: string;
  reference: string;
  amount_pence: number;
  status: string;
  note: string;
}

export interface DashboardData {
  mode: 'live' | 'test';
  month: ReportRow & {label: string; from: string; to: string};
  expiring: PaymentRequest[];
  recent_paid: PaymentRequest[];
  attention: {request: PaymentRequest; reason: string; since: string | null}[];
}

export interface ReportExport {
  filename: string;
  rows: number;
  csv: string;
}

/** A refused request, as WordPress serialises a WP_Error. */
export interface ApiError {
  code: string;
  message: string;
  status: number;
  fields: Record<string, string>;
  data: Record<string, unknown>;
}
