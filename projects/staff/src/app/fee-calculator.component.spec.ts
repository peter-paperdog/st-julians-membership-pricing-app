import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient, withXhr} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {FeeCalculatorComponent, FeeResult} from './fee-calculator.component';

describe('FeeCalculatorComponent', () => {
  let fixture: ComponentFixture<FeeCalculatorComponent>;
  let c: FeeCalculatorComponent;
  let http: HttpTestingController;

  function setUp(requestType: string): void {
    TestBed.configureTestingModule({
      imports: [FeeCalculatorComponent],
      providers: [provideHttpClient(withXhr()), provideHttpClientTesting()],
    });
    fixture = TestBed.createComponent(FeeCalculatorComponent);
    c = fixture.componentInstance;
    c.requestType = requestType;
    fixture.detectChanges();
    http = TestBed.inject(HttpTestingController);
  }

  afterEach(() => http.verify());

  it('adds the entrance fee for a new membership unless they were members before', () => {
    setUp('new_membership');
    c.adults = 2;
    expect(c.breakdown()).toEqual(jasmine.objectContaining({name: 'full couple', annual: 1550, entrance: 400, total: 1950}));
    c.pastMember = true;
    expect(c.breakdown()?.total).toBe(1550);
  });

  it('charges only the yearly price for a renewal, at the country rate when far away', () => {
    setUp('membership_renewal');
    c.adults = 1;
    c.children = 2;
    c.country = true;
    expect(c.breakdown()).toEqual(jasmine.objectContaining({name: 'country family of 3', annual: 1310, annualOriginal: 1800, entrance: 0, total: 1310}));
    c.type = 'social';
    expect(c.breakdown()?.name).toBe('social family of 3');
  });

  it('refuses households the calculator does not offer', () => {
    setUp('membership_renewal');
    c.adults = 0;
    c.seniors = 0;
    expect(c.breakdown()).toBeNull();
    c.adults = 2;
    c.seniors = 1;
    expect(c.breakdown()).toBeNull();
  });

  it('hands back the amount and what it is made of', () => {
    setUp('new_membership');
    let result: FeeResult | undefined;
    c.used.subscribe(r => result = r);
    c.adults = 1;
    c.use(c.breakdown()!);
    expect(result).toEqual({amount: '975.00', basis: 'Full individual: £775.00 a year + £200.00 entrance fee'});
  });

  it('looks the postcode up and sets the country rate from the distance', () => {
    setUp('membership_renewal');
    c.postcode = 'se1 4pr';
    c.lookUp();
    const req = http.expectOne('https://api.postcodes.io/postcodes/SE1%204PR');
    expect(req.request.headers.has('X-WP-Nonce')).toBeFalse();
    req.flush({result: {latitude: 51.4975, longitude: -0.0886}});
    expect(c.country).toBeTrue();
    expect(c.distanceNote()).toContain('country rate');
  });

  it('does not call the lookup for something that is not a postcode', () => {
    setUp('membership_renewal');
    c.postcode = 'nope';
    c.lookUp();
    http.expectNone(() => true);
    expect(c.distanceNote()).toContain('full UK postcode');
  });
});
