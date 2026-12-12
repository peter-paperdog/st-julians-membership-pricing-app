import {TestBed} from '@angular/core/testing';
import {HttpClient, HttpErrorResponse, provideHttpClient, withInterceptors, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {ApiService, toApiError, wpNonceInterceptor} from './api.service';
import {ApiError} from './models';
import {installBootConfig} from './testing';

describe('ApiService', () => {
  let api: ApiService;
  let http: HttpTestingController;

  beforeEach(() => {
    installBootConfig();
    TestBed.configureTestingModule({
      providers: [provideHttpClient(withXhr(), withInterceptors([wpNonceInterceptor])), provideHttpClientTesting()],
    });
    api = TestBed.inject(ApiService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('sends the WordPress nonce on every call to the plugin', () => {
    api.config().subscribe();
    const req = http.expectOne('/wp-json/stj-payment-links/v1/config');
    expect(req.request.headers.get('X-WP-Nonce')).toBe('nonce-123');
    req.flush({});
  });

  it('never sends the nonce to another site', () => {
    TestBed.inject(HttpClient).get('https://api.postcodes.io/postcodes/TN156AA').subscribe();
    const req = http.expectOne('https://api.postcodes.io/postcodes/TN156AA');
    expect(req.request.headers.has('X-WP-Nonce')).toBe(false);
    req.flush({});
  });

  it('only sends the list filters that are set', () => {
    api.list(2, '', 'BK/1').subscribe();
    const req = http.expectOne(r => r.url.endsWith('/requests'));
    expect(req.request.params.get('page')).toBe('2');
    expect(req.request.params.has('status')).toBe(false);
    expect(req.request.params.get('search')).toBe('BK/1');
    req.flush({items: [], total: 0, page: 2, per_page: 25});
  });

  it('sends the idempotency key and the requests to replace on create', () => {
    api.create({request_type: 'booking_deposit', member_name: 'Jane Member', member_reference: 'BK/1', amount: '250', email: '', secretary_approved: false, expires_in_days: 14, reminder: false}, 'key-1', [4]).subscribe();
    const req = http.expectOne('/wp-json/stj-payment-links/v1/requests');
    expect(req.request.body.idempotency_key).toBe('key-1');
    expect(req.request.body.replace_request_ids).toEqual([4]);
    req.flush({id: 9});
  });

  it('turns a WP_Error response into an ApiError with field errors', () => {
    let error: ApiError | undefined;
    api.preview({request_type: '', member_name: '', member_reference: '', amount: '', email: '', secretary_approved: false, expires_in_days: 14, reminder: false}).subscribe({error: e => error = e});
    http.expectOne(r => r.url.endsWith('/requests/preview')).flush(
      {code: 'invalid_request', message: 'Please correct the highlighted fields.', data: {status: 422, fields: {amount: 'Enter an amount'}}},
      {status: 422, statusText: 'Unprocessable'});
    expect(error).toEqual(expect.objectContaining({code: 'invalid_request', status: 422, fields: {amount: 'Enter an amount'}}));
  });
});

describe('toApiError', () => {
  it('explains an expired nonce', () => {
    const e = toApiError(new HttpErrorResponse({status: 403, error: {code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed'}}));
    expect(e.message).toContain('session has expired');
  });

  it('explains a network failure and a non-JSON error', () => {
    expect(toApiError(new HttpErrorResponse({status: 0})).message).toContain('Could not reach the website');
    const html = toApiError(new HttpErrorResponse({status: 502, error: '<html>Bad gateway</html>'}));
    expect(html.code).toBe('http_error');
    expect(html.message).toContain('HTTP 502');
  });

  it('handles errors that are not HTTP errors', () => {
    expect(toApiError(new Error('boom'))).toEqual(expect.objectContaining({code: 'unknown', message: 'boom'}));
  });
});
