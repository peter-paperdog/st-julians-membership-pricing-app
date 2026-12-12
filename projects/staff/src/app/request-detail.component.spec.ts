import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {RequestDetailComponent} from './request-detail.component';
import {CONFIG, detail, installBootConfig} from './testing';

describe('RequestDetailComponent', () => {
  let fixture: ComponentFixture<RequestDetailComponent>;
  let component: RequestDetailComponent;
  let http: HttpTestingController;

  function open(id = 1): void {
    component.id = id;
    component.ngOnChanges();
  }

  beforeEach(() => {
    vi.useFakeTimers();
    installBootConfig();
    TestBed.configureTestingModule({
      imports: [RequestDetailComponent],
      providers: [provideHttpClient(withXhr()), provideHttpClientTesting()],
    });
    fixture = TestBed.createComponent(RequestDetailComponent);
    component = fixture.componentInstance;
    component.config = CONFIG;
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    fixture.destroy();
    http.verify();
    vi.useRealTimers();
  });

  it('says whether the link was emailed right after creating it, then only once', () => {
    component.created = {id: 1, emailed: false};
    open();
    http.expectOne(r => r.url.endsWith('/requests/1')).flush(detail({email: 'member@example.test'}));
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('the email could not be sent');

    component.run('send-email');
    http.expectOne(r => r.url.endsWith('/requests/1/send-email')).flush(detail({email: 'member@example.test'}));
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).not.toContain('the email could not be sent');
    expect(fixture.nativeElement.textContent).toContain('Email sent to member@example.test.');
  });

  it('notices on its own when the member pays while the page is open', () => {
    open();
    http.expectOne(r => r.url.endsWith('/requests/1')).flush(detail());
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('Awaiting payment');

    vi.advanceTimersByTime(15000);
    http.expectOne(r => r.url.endsWith('/requests/1')).flush(detail());
    vi.advanceTimersByTime(15000);
    http.expectOne(r => r.url.endsWith('/requests/1')).flush(detail({status: 'paid', paid_at: '2026-12-12T18:20:00+00:00'}));
    fixture.detectChanges();
    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('Payment received. The member has paid.');

    // Paid: nothing left to wait for.
    vi.advanceTimersByTime(60000);
    http.expectNone(r => r.url.endsWith('/requests/1'));
  });

  it('keeps provider ids out of the way, under Technical details', () => {
    open();
    http.expectOne(r => r.url.endsWith('/requests/1')).flush(detail());
    fixture.detectChanges();
    const details = fixture.nativeElement.querySelector('details.stj-card') as HTMLDetailsElement;
    expect(details.open).toBe(false);
    expect(details.textContent).toContain('plink_1');
    expect(fixture.nativeElement.querySelector('h2').textContent).toContain('Jane Member');
  });
});
