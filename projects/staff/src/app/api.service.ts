import {Injectable, inject} from '@angular/core';
import {HttpClient, HttpErrorResponse, HttpInterceptorFn, HttpParams} from '@angular/common/http';
import {Observable, catchError, throwError} from 'rxjs';
import {ApiError, DashboardData, PaymentRequestDetail, Preview, RefundForm, ReportExport, ReportSummary, RequestForm, RequestList, StaffConfig} from './models';

/** Rendered by AdminPage.php into the admin screen before the app loads. */
interface BootConfig {
  restRoot: string;
  nonce: string;
  clubName: string;
}

export function bootConfig(): BootConfig {
  const el = document.getElementById('stj-payment-links-config');
  if (!el?.textContent) {
    throw new Error('Payment links: the admin page did not provide its configuration.');
  }
  return JSON.parse(el.textContent) as BootConfig;
}

/**
 * Same-origin REST calls authenticate with the WordPress login cookie plus this nonce. Only calls to the
 * plugin's own REST root get it: the nonce must never reach another site (e.g. the postcode lookup).
 */
export const wpNonceInterceptor: HttpInterceptorFn = (req, next) => {
  const config = bootConfig();
  return req.url.startsWith(config.restRoot) ? next(req.clone({setHeaders: {'X-WP-Nonce': config.nonce}})) : next(req);
};

export type RequestAction = 'cancel' | 'retry' | 'refresh' | 'send-email';

@Injectable({providedIn: 'root'})
export class ApiService {
  private readonly http = inject(HttpClient);
  private readonly root = bootConfig().restRoot;

  config(): Observable<StaffConfig> {
    return this.wrap(this.http.get<StaffConfig>(this.root + 'config'));
  }

  list(page: number, status: string, search: string): Observable<RequestList> {
    let params = new HttpParams().set('page', page);
    if (status) {
      params = params.set('status', status);
    }
    if (search) {
      params = params.set('search', search);
    }
    return this.wrap(this.http.get<RequestList>(this.root + 'requests', {params}));
  }

  dashboard(): Observable<DashboardData> {
    return this.wrap(this.http.get<DashboardData>(this.root + 'dashboard'));
  }

  reportSummary(from: string, to: string, mode: string): Observable<ReportSummary> {
    const params = new HttpParams().set('from', from).set('to', to).set('mode', mode);
    return this.wrap(this.http.get<ReportSummary>(this.root + 'reports/summary', {params}));
  }

  reportExport(from: string, to: string, mode: string): Observable<ReportExport> {
    const params = new HttpParams().set('from', from).set('to', to).set('mode', mode);
    return this.wrap(this.http.get<ReportExport>(this.root + 'reports/export', {params}));
  }

  get(id: number): Observable<PaymentRequestDetail> {
    return this.wrap(this.http.get<PaymentRequestDetail>(`${this.root}requests/${id}`));
  }

  preview(form: RequestForm): Observable<Preview> {
    return this.wrap(this.http.post<Preview>(this.root + 'requests/preview', form));
  }

  create(form: RequestForm, idempotencyKey: string, replaceRequestIds: number[]): Observable<PaymentRequestDetail> {
    return this.wrap(this.http.post<PaymentRequestDetail>(this.root + 'requests', {
      ...form,
      idempotency_key: idempotencyKey,
      replace_request_ids: replaceRequestIds,
    }));
  }

  action(id: number, action: RequestAction): Observable<PaymentRequestDetail> {
    return this.wrap(this.http.post<PaymentRequestDetail>(`${this.root}requests/${id}/${action}`, {}));
  }

  refund(id: number, form: RefundForm, idempotencyKey: string): Observable<PaymentRequestDetail> {
    return this.wrap(this.http.post<PaymentRequestDetail>(`${this.root}requests/${id}/refund`, {...form, idempotency_key: idempotencyKey}));
  }

  private wrap<T>(call: Observable<T>): Observable<T> {
    return call.pipe(catchError((e: HttpErrorResponse) => throwError(() => toApiError(e))));
  }
}

export function toApiError(e: unknown): ApiError {
  if (e instanceof HttpErrorResponse) {
    const body = (e.error && typeof e.error === 'object') ? e.error as Record<string, unknown> : {};
    const data = (body['data'] && typeof body['data'] === 'object') ? body['data'] as Record<string, unknown> : {};
    const fields = (data['fields'] && typeof data['fields'] === 'object') ? data['fields'] as Record<string, string> : {};
    let message = typeof body['message'] === 'string' ? body['message'] : '';
    if (!message) {
      message = e.status === 0
        ? 'Could not reach the website. Check your connection and try again.'
        : `The request failed (HTTP ${e.status}). Please try again.`;
    }
    if (body['code'] === 'rest_cookie_invalid_nonce') {
      message = 'Your session has expired. Reload the page and try again.';
    }
    return {code: typeof body['code'] === 'string' ? body['code'] : 'http_error', message, status: e.status, fields, data};
  }
  return {code: 'unknown', message: e instanceof Error ? e.message : 'Something went wrong.', status: 0, fields: {}, data: {}};
}
