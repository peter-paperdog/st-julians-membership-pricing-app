import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {RefundPanelComponent} from './refund-panel.component';
import {CONFIG, detail, installBootConfig} from './testing';

describe('RefundPanelComponent', () => {
  let fixture: ComponentFixture<RefundPanelComponent>;
  let component: RefundPanelComponent;
  let http: HttpTestingController;
  const paid = detail({status: 'paid', amount_pence: 25000, refundable_pence: 25000});

  function setUp(r = paid, config = CONFIG): void {
    installBootConfig();
    TestBed.configureTestingModule({imports: [RefundPanelComponent], providers: [provideHttpClient(withXhr()), provideHttpClientTesting()]});
    fixture = TestBed.createComponent(RefundPanelComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('r', r);
    fixture.componentRef.setInput('config', config);
    fixture.detectChanges();
    http = TestBed.inject(HttpTestingController);
  }

  afterEach(() => http.verify());

  function refundButton(): HTMLButtonElement {
    return Array.from(fixture.nativeElement.querySelectorAll('button') as NodeListOf<HTMLButtonElement>)
      .find(b => b.textContent!.trim().startsWith('Refund '))!;
  }

  it('is hidden from staff who cannot refund', () => {
    setUp(paid, {...CONFIG, can_refund: false});
    expect(fixture.nativeElement.textContent).not.toContain('Refund…');
  });

  it('offers the remaining amount and needs confirmation', () => {
    setUp();
    component.start();
    fixture.detectChanges();
    expect(component.form.amount).toBe('250.00');
    expect(refundButton().disabled).toBeTrue();
    component.confirmed = true;
    fixture.detectChanges();
    expect(refundButton().disabled).toBeFalse();
    expect(refundButton().textContent).toContain('£250.00');
  });

  it('repeats the same key after an unconfirmed refund, and a new one after a refusal', () => {
    setUp();
    component.start();
    component.confirmed = true;
    component.submit();
    const first = http.expectOne(r => r.url.endsWith('/requests/1/refund'));
    const key = first.request.body.idempotency_key;
    first.flush({code: 'refund_unconfirmed', message: 'Press Refund again', data: {status: 502}}, {status: 502, statusText: 'Bad Gateway'});

    component.submit();
    const second = http.expectOne(r => r.url.endsWith('/requests/1/refund'));
    expect(second.request.body.idempotency_key).toBe(key);
    second.flush({code: 'refund_failed', message: 'Refused', data: {status: 409}}, {status: 409, statusText: 'Conflict'});

    expect(component.confirmed).toBeFalse();
    component.confirmed = true;
    component.submit();
    const third = http.expectOne(r => r.url.endsWith('/requests/1/refund'));
    expect(third.request.body.idempotency_key).not.toBe(key);
    third.flush(detail({status: 'paid', refunded_pence: 25000}));
  });

  it('emits the updated request after a refund', () => {
    setUp();
    let updated = 0;
    component.updated.subscribe(r => updated = r.refunded_pence);
    component.start();
    component.confirmed = true;
    component.submit();
    http.expectOne(r => r.url.endsWith('/refund')).flush(detail({status: 'paid', refunded_pence: 25000}));
    expect(updated).toBe(25000);
    expect(component.open()).toBeFalse();
  });
});
