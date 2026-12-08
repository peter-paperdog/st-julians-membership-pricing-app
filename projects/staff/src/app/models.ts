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
}

export interface PaymentRequest {
  id: number;
  public_id: string;
  request_type: string;
  request_type_label: string;
  reference_label: string;
  member_reference: string;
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
  last_error: string | null;
}

export interface RequestEvent {
  event: string;
  user: string | null;
  details: Record<string, unknown> | null;
  created_at: string;
}

export interface PaymentRequestDetail extends PaymentRequest {
  events: RequestEvent[];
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
  member_reference: string;
  amount: string;
  email: string;
  secretary_approved: boolean;
}

export interface Preview {
  request: {
    request_type: string;
    request_type_label: string;
    reference_label: string;
    member_reference: string;
    amount_pence: number;
    amount_formatted: string;
    currency: string;
    email: string | null;
    secretary_approved: boolean;
  };
  open_requests: PaymentRequest[];
  recently_paid: PaymentRequest[];
  idempotency_key: string;
  provider: ProviderInfo | null;
}

/** A refused request, as WordPress serialises a WP_Error. */
export interface ApiError {
  code: string;
  message: string;
  status: number;
  fields: Record<string, string>;
  data: Record<string, unknown>;
}
