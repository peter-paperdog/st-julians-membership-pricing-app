import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {ReportComponent, presetRange} from './report.component';
import {ReportRow, ReportSummary} from './models';
import {CONFIG, installBootConfig} from './testing';

function row(overrides: Partial<ReportRow> = {}): ReportRow {
  return {payments: 0, received_pence: 0, refunds: 0, refunded_pence: 0, net_pence: 0, outstanding: 0, outstanding_pence: 0, ...overrides};
}

function summary(): ReportSummary {
  return {
    from: '2026-12-01', to: '2026-12-31', mode: 'test',
    rows: [
      row({request_type: 'membership_renewal', label: 'Membership renewal', payments: 2, received_pence: 185000, refunds: 1, refunded_pence: 2500, net_pence: 182500}),
      row({request_type: 'booking_deposit', label: 'Booking deposit', outstanding: 1, outstanding_pence: 25000}),
    ],
    total: row({payments: 2, received_pence: 185000, refunds: 1, refunded_pence: 2500, net_pence: 182500, outstanding: 1, outstanding_pence: 25000}),
    transactions: [
      {at: '2026-12-03T10:00:00+00:00', kind: 'Payment', request_id: 3, public_id: 'STJ-1', type: 'Membership renewal', name: 'Ann Lee',
        reference: 'M-1', amount_pence: 92500, status: 'Part refunded', note: ''},
      {at: '2026-12-04T10:00:00+00:00', kind: 'Refund', request_id: 3, public_id: 'STJ-1', type: 'Membership renewal', name: 'Ann Lee',
        reference: 'M-1', amount_pence: -2500, status: 'Refunded', note: 'Requested by the member'},
    ],
  };
}

describe('presetRange', () => {
  const today = new Date(2026, 0, 15); // 15 January 2026

  it('gives whole calendar months and years', () => {
    expect(presetRange('this_month', today)).toEqual({from: '2026-01-01', to: '2026-01-31'});
    expect(presetRange('last_month', today)).toEqual({from: '2025-12-01', to: '2025-12-31'});
    expect(presetRange('this_year', today)).toEqual({from: '2026-01-01', to: '2026-12-31'});
    expect(presetRange('last_year', today)).toEqual({from: '2025-01-01', to: '2025-12-31'});
    expect(presetRange('this_month', new Date(2028, 1, 10))).toEqual({from: '2028-02-01', to: '2028-02-29'});
  });
});

describe('ReportComponent', () => {
  let fixture: ComponentFixture<ReportComponent>;
  let c: ReportComponent;
  let http: HttpTestingController;
  let saved: {filename: string; content: string} | null;

  beforeEach(() => {
    installBootConfig();
    TestBed.configureTestingModule({
      imports: [ReportComponent],
      providers: [provideHttpClient(withXhr()), provideHttpClientTesting()],
    });
    fixture = TestBed.createComponent(ReportComponent);
    c = fixture.componentInstance;
    c.config = CONFIG;
    saved = null;
    vi.spyOn(c as unknown as {save: (f: string, t: string) => void}, 'save').mockImplementation((filename: string, content: string) => saved = {filename, content});
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => http.verify());

  it('loads this month for the configured mode and shows the totals', () => {
    const range = presetRange('this_month');
    const req = http.expectOne(r => r.url.endsWith('/reports/summary'));
    expect(req.request.params.get('from')).toBe(range.from);
    expect(req.request.params.get('to')).toBe(range.to);
    expect(req.request.params.get('mode')).toBe('test');
    req.flush(summary());
    fixture.detectChanges();

    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('£1,850.00');
    expect(text).toContain('−£25.00');
    expect(text).toContain('£1,825.00');
    expect(text).toContain('1 · £250.00');
    expect(text).toContain('Test payments: no real money');
    expect(text).toContain('Ann Lee');
    expect(text).toContain('Refunded (Requested by the member)');
  });

  it('downloads the CSV the server built', () => {
    http.expectOne(r => r.url.endsWith('/reports/summary')).flush(summary());
    fixture.detectChanges();
    c.download();
    http.expectOne(r => r.url.endsWith('/reports/export')).flush({filename: 'stjulians-payments.csv', rows: 3, csv: 'Date,Time\r\n'});
    expect(saved).toEqual({filename: 'stjulians-payments.csv', content: 'Date,Time\r\n'});
    expect(c.notice()).toContain('3 rows');
  });

  it('shows the server message for a bad period', () => {
    http.expectOne(r => r.url.endsWith('/reports/summary')).flush(summary());
    c.from = '2026-12-31';
    c.to = '2026-12-01';
    c.load();
    http.expectOne(r => r.url.endsWith('/reports/summary')).flush(
      {code: 'invalid_range', message: 'The end date is before the start date.', data: {status: 400}}, {status: 400, statusText: 'Bad Request'});
    expect(c.error()).toBe('The end date is before the start date.');
    expect(c.summary()).toBeNull();
  });
});
