import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpTestingController } from '@angular/common/http/testing';
import { PrecalculationComponent } from './precalculation.component';
import { TitleService } from '../../services/title.service';
import { CLUB_COORDINATES } from '../../pricing/membership-pricing';
import { pageTestModule } from '../test-setup';

describe('PrecalculationComponent', () => {
  let component: PrecalculationComponent;
  let fixture: ComponentFixture<PrecalculationComponent>;
  let http: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule(pageTestModule(PrecalculationComponent, {data: {title: 'Pricing Calculator'}}))
      .compileComponents();

    fixture = TestBed.createComponent(PrecalculationComponent);
    component = fixture.componentInstance;
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => http.verify());

  /** One adult, no children, not a past member, living at the given coordinates. */
  function fillInIndividual(latitude: number, longitude: number): void {
    component.selectMembership('full');
    component.setAdults(1);
    component.setSeniors(0);
    component.setChildren(0);
    component.pastMember(false);
    component.membershipForm.get('postcode')!.setValue('tn15 6aa');
    http.expectOne('https://api.postcodes.io/postcodes/TN156AA').flush({result: {latitude, longitude}});
    fixture.detectChanges();
  }

  it('sets the page title from the route', () => {
    let title = '';
    TestBed.inject(TitleService).currentTitle.subscribe(t => title = t);
    expect(title).toBe('Pricing Calculator');
  });

  it('shows no price until the form is complete', () => {
    component.selectMembership('full');
    component.setAdults(1);
    expect(component.costs).toBeUndefined();
  });

  it('prices a full membership near the club, with the entrance fee', () => {
    fillInIndividual(CLUB_COORDINATES.latitude, CLUB_COORDINATES.longitude);
    expect(component.membershipForm.get('postcode')!.value).toBe('TN15 6AA');
    expect(component.membershipForm.get('distance')!.value).toBe(0);
    expect(component.costs).toEqual(expect.objectContaining({annual_cost: 775, entrance_fee: 200}));
  });

  it('takes a postcode typed with its space, tidies it and looks it up without the space', () => {
    const input = (fixture.nativeElement as HTMLElement).querySelector('#postcode') as HTMLInputElement;
    expect(input.maxLength).toBe(8);
    input.value = 'tn15  6aa';
    input.dispatchEvent(new Event('input'));
    expect(component.membershipForm.get('postcode')!.value).toBe('TN15 6AA');
    http.expectOne('https://api.postcodes.io/postcodes/TN156AA').flush({result: CLUB_COORDINATES});
    expect(component.membershipForm.get('distance')!.value).toBe(0);
  });

  it('says what a valid postcode looks like', () => {
    const control = component.membershipForm.get('postcode')!;
    control.setValue('TN15 6');
    control.markAsTouched();
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).textContent).toContain('Enter a full UK postcode, for example TN15 6AA.');
    expect((fixture.nativeElement as HTMLElement).textContent).not.toContain('Postcode is required.');
  });

  it('gives the country rate beyond 12.5 miles', () => {
    fillInIndividual(51.5074, -0.1278); // central London, about 20 miles away
    expect(component.membershipForm.get('distance')!.value).toBeGreaterThan(12.5);
    expect(component.costs).toEqual(expect.objectContaining({annual_cost: 575, annual_cost_original: 775}));
  });

  it('passes the answers to the application form', () => {
    fillInIndividual(CLUB_COORDINATES.latitude, CLUB_COORDINATES.longitude);
    const navigate = vi.spyOn((component as unknown as {router: {navigate: (...a: unknown[]) => Promise<boolean>}}).router, 'navigate')
      .mockResolvedValue(true);
    component.onSubmit();
    expect(navigate).toHaveBeenCalledWith(['/application-form'],
      {queryParams: expect.objectContaining({membership_type: 'full', adults: 1, postcode: 'TN15 6AA', distance: 0})});
  });
});
