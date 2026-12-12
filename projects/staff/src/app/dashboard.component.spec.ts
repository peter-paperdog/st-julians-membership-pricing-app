import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {DashboardComponent} from './dashboard.component';
import {DashboardData} from './models';
import {installBootConfig, request} from './testing';

function data(overrides: Partial<DashboardData> = {}): DashboardData {
  return {
    mode: 'test',
    month: {label: 'December 2026', from: '2026-12-01', to: '2026-12-31', payments: 2, received_pence: 300, refunds: 2, refunded_pence: 200,
      net_pence: 100, outstanding: 1, outstanding_pence: 25000},
    expiring: [request({id: 7, member_reference: 'BK/7', display_name: 'Ann Lee', expires_at: '2026-12-10T10:00:00+00:00'})],
    recent_paid: [request({id: 4, member_reference: 'BK/4', display_name: 'Bob Day', status: 'paid', amount_formatted: '£2.00', paid_at: '2026-12-08T17:31:00+00:00'})],
    attention: [{request: request({id: 9, public_id: 'STJ-261208-AAAAA', member_reference: 'M-9', display_name: 'Cy Moss'}), reason: 'Paid twice: refund one payment', since: '2026-12-08T18:00:00+00:00'}],
    ...overrides,
  };
}

describe('DashboardComponent', () => {
  let fixture: ComponentFixture<DashboardComponent>;
  let http: HttpTestingController;

  beforeEach(() => {
    installBootConfig();
    TestBed.configureTestingModule({
      imports: [DashboardComponent],
      providers: [provideHttpClient(withXhr()), provideHttpClientTesting()],
    });
    fixture = TestBed.createComponent(DashboardComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => http.verify());

  it('shows the month, open links, expiring links, latest payments and what needs attention', () => {
    http.expectOne(r => r.url.endsWith('/dashboard')).flush(data());
    fixture.detectChanges();
    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('Received in December 2026');
    expect(text).toContain('£3.00');
    expect(text).toContain('£2.00 refunded');
    expect(text).toContain('£250.00');
    expect(text).toContain('Ann Lee');
    expect(text).toContain('Bob Day');
    expect(text).toContain('Needs attention');
    expect(text).toContain('Paid twice: refund one payment');
    expect(text).toContain('Cy Moss');
  });

  it('opens a request from the attention list', () => {
    let opened = 0;
    fixture.componentInstance.open.subscribe((id: number) => opened = id);
    http.expectOne(r => r.url.endsWith('/dashboard')).flush(data());
    fixture.detectChanges();
    (fixture.nativeElement.querySelector('.stj-attention a') as HTMLAnchorElement).click();
    expect(opened).toBe(9);
  });

  it('hides the attention box when nothing needs it and stays quiet on errors', () => {
    http.expectOne(r => r.url.endsWith('/dashboard')).flush(data({attention: []}));
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.stj-attention')).toBeNull();

    fixture.componentInstance.ngOnInit();
    http.expectOne(r => r.url.endsWith('/dashboard')).flush({code: 'x', message: 'x'}, {status: 500, statusText: 'Error'});
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent.trim()).toBe('');
  });
});
