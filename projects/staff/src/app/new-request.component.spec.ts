import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {NewRequestComponent} from './new-request.component';
import {CONFIG, installBootConfig, preview, request} from './testing';

describe('NewRequestComponent', () => {
  let fixture: ComponentFixture<NewRequestComponent>;
  let component: NewRequestComponent;
  let http: HttpTestingController;

  beforeEach(() => {
    installBootConfig();
    TestBed.configureTestingModule({
      imports: [NewRequestComponent],
      providers: [provideHttpClient(withXhr()), provideHttpClientTesting()],
    });
    fixture = TestBed.createComponent(NewRequestComponent);
    component = fixture.componentInstance;
    component.config = CONFIG;
    fixture.detectChanges();
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  function fill(type = 'booking_deposit'): void {
    component.form = {request_type: type, member_reference: 'BK/1', amount: '250', email: '', secretary_approved: true, expires_in_days: 30, reminder: false};
  }

  function createButton(): HTMLButtonElement {
    return Array.from(fixture.nativeElement.querySelectorAll('button') as NodeListOf<HTMLButtonElement>)
      .find(b => b.textContent!.includes('Create payment link'))!;
  }

  it('drops the secretary approval for types that do not need it', () => {
    fill('booking_deposit');
    component.review();
    const req = http.expectOne(r => r.url.endsWith('/requests/preview'));
    expect(req.request.body.secretary_approved).toBeFalse();
    expect(req.request.body.expires_in_days).toBe(30);
    req.flush(preview());
  });

  it('shows field errors from the server next to the form', () => {
    fill();
    component.review();
    http.expectOne(r => r.url.endsWith('/requests/preview')).flush(
      {code: 'invalid_request', message: 'Please correct the highlighted fields.', data: {status: 422, fields: {amount: 'Enter an amount in pounds'}}},
      {status: 422, statusText: 'Unprocessable'});
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('Enter an amount in pounds');
    expect(component.preview()).toBeNull();
  });

  it('needs explicit confirmation before replacing an open request', () => {
    fill();
    component.review();
    http.expectOne(r => r.url.endsWith('/requests/preview')).flush(preview({open_requests: [request({id: 4})]}));
    fixture.detectChanges();
    expect(createButton().disabled).toBeTrue();

    component.confirmReplace = true;
    fixture.detectChanges();
    expect(createButton().disabled).toBeFalse();

    let created: number | undefined;
    component.created.subscribe(id => created = id);
    createButton().click();
    const req = http.expectOne(r => r.url.endsWith('/requests') && r.method === 'POST');
    expect(req.request.body.replace_request_ids).toEqual([4]);
    expect(req.request.body.idempotency_key).toBe(preview().idempotency_key);
    req.flush({...request({id: 9}), events: []});
    expect(created).toBe(9);
  });

  it('needs a duplicate check when the reference was paid recently', () => {
    fill();
    component.review();
    http.expectOne(r => r.url.endsWith('/requests/preview')).flush(preview({recently_paid: [request({status: 'paid'})]}));
    fixture.detectChanges();
    expect(createButton().disabled).toBeTrue();
    component.confirmDuplicate = true;
    fixture.detectChanges();
    expect(createButton().disabled).toBeFalse();
  });

  it('goes back to the form when the situation changed since the preview', () => {
    fill();
    component.review();
    http.expectOne(r => r.url.endsWith('/requests/preview')).flush(preview());
    component.create(component.preview()!);
    http.expectOne(r => r.url.endsWith('/requests') && r.method === 'POST').flush(
      {code: 'open_request_exists', message: 'BK/1 already has an open payment request.', data: {status: 409}},
      {status: 409, statusText: 'Conflict'});
    expect(component.preview()).toBeNull();
    expect(component.error()?.code).toBe('open_request_exists');
  });

  it('keeps the preview for errors a retry can fix', () => {
    fill();
    component.review();
    http.expectOne(r => r.url.endsWith('/requests/preview')).flush(preview());
    component.create(component.preview()!);
    http.expectOne(r => r.url.endsWith('/requests') && r.method === 'POST').flush(
      {code: 'no_provider', message: 'No payment provider is configured.', data: {status: 503}},
      {status: 503, statusText: 'Unavailable'});
    expect(component.preview()).not.toBeNull();
    expect(component.busy()).toBeFalse();
  });

  it('offers a reminder only with an email address and drops it without one', async () => {
    component.form.request_type = 'booking_deposit';
    fixture.detectChanges();
    await fixture.whenStable();
    const box = () => fixture.nativeElement.querySelector('input[name="reminder"]') as HTMLInputElement;
    expect(box().disabled).toBeTrue();
    expect(fixture.nativeElement.textContent).toContain('3 days before the link expires');

    fill();
    component.form.reminder = true;
    component.review();
    expect(http.expectOne(r => r.url.endsWith('/requests/preview')).request.body.reminder).toBeFalse();
  });

  it('sends the reminder choice and shows when it will go', () => {
    fill();
    component.form.email = 'member@example.test';
    component.form.reminder = true;
    component.review();
    const req = http.expectOne(r => r.url.endsWith('/requests/preview'));
    expect(req.request.body.reminder).toBeTrue();
    const p = preview();
    req.flush({...p, request: {...p.request, email: 'member@example.test', reminder: true, remind_at: '2026-12-19T16:28:46+00:00'}});
    fixture.detectChanges();
    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('if still unpaid');
    expect(text).toContain('Emailed to the member when they pay');
  });

  it('says who is emailed when the request is paid', () => {
    expect(component.whoIsNotified()).toBe('You get an email when it is paid.');
    component.config = {...CONFIG, notifications: {...CONFIG.notifications, extra_recipients: 2}};
    expect(component.whoIsNotified()).toContain('so do 2 club addresses');
  });

  it('sends the fee basis only while the calculated amount is unchanged', () => {
    fill('membership_renewal');
    component.useFee({amount: '1310.00', basis: 'Country family of 3: £1,310.00 a year'});
    expect(component.form.amount).toBe('1310.00');
    component.review();
    let req = http.expectOne(r => r.url.endsWith('/requests/preview'));
    expect(req.request.body.fee_basis).toBe('Country family of 3: £1,310.00 a year');
    req.flush(preview());

    component.edit();
    component.form.amount = '1200.00';
    component.review();
    req = http.expectOne(r => r.url.endsWith('/requests/preview'));
    expect(req.request.body.fee_basis).toBeUndefined();
    req.flush(preview());
  });

  it('offers the fee calculator for membership types only', () => {
    fill('booking_deposit');
    expect(component.isMembership()).toBeFalse();
    component.form.request_type = 'new_membership';
    expect(component.isMembership()).toBeTrue();
  });
});
