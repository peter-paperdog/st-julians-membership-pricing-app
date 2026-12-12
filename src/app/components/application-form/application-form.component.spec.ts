import { TestBed } from '@angular/core/testing';
import { Params } from '@angular/router';
import { ApplicationFormComponent } from './application-form.component';
import { ApplicationSheetComponent } from '../application-sheet/application-sheet.component';
import { TitleService } from '../../services/title.service';
import { pageTestModule } from '../test-setup';

/** A date of birth `years` (and a few days) ago, as a date input gives it. */
function bornYearsAgo(years: number): string {
  const date = new Date();
  date.setFullYear(date.getFullYear() - years);
  date.setDate(date.getDate() - 10);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

const FAMILY: Params = {
  membership_type: 'full', adults: '1', seniors: '1', children: '2', nanny: 'true', pastMember: 'false',
  postcode: 'TN15 6AA', distance: '3.2',
};

async function setUp(queryParams: Params) {
  await TestBed.configureTestingModule(pageTestModule(ApplicationFormComponent, {
    data: {title: 'Membership Application'},
    queryParams,
  }, [ApplicationSheetComponent])).compileComponents();
  const fixture = TestBed.createComponent(ApplicationFormComponent);
  fixture.detectChanges();
  return {fixture, c: fixture.componentInstance, text: () => (fixture.nativeElement as HTMLElement).textContent ?? ''};
}

function fillIn(c: ApplicationFormComponent) {
  c.grownUps.at(0).patchValue({title: 'Ms', firstName: 'Ada', lastName: 'Lovelace', dateOfBirth: bornYearsAgo(40),
    mobile: '07700 900123', email: 'ada@example.com'});
  c.grownUps.at(1).patchValue({title: 'Mr', firstName: 'William', lastName: 'King', dateOfBirth: bornYearsAgo(70)});
  c.children.at(0).patchValue({firstName: 'Byron', lastName: 'King', dateOfBirth: bornYearsAgo(10)});
  c.children.at(1).patchValue({firstName: 'Annabella', lastName: 'King', dateOfBirth: bornYearsAgo(8)});
  c.form.patchValue({nanny: {name: 'Mary Poppins', dateOfBirth: bornYearsAgo(30)}, address: '1 Test Lane\nSevenoaks',
    seconder: 'Charles Babbage', agreeRules: true});
}

describe('ApplicationFormComponent', () => {
  it('sends people to the calculator when they arrive without a household', async () => {
    const {c, text} = await setUp({});

    let title = '';
    TestBed.inject(TitleService).currentTitle.subscribe(t => title = t);
    expect(title).toBe('Membership Application');
    expect(c.membership).toBeUndefined();
    expect(text()).toContain('Start with the membership calculator');
  });

  it('refuses a household the calculator does not offer', async () => {
    const {c} = await setUp({...FAMILY, adults: '2', seniors: '1'});
    expect(c.membership).toBeUndefined();
  });

  it('builds a section per person from the query params and shows the fees', async () => {
    const {c, text} = await setUp(FAMILY);

    expect(c.grownUps.controls.map(g => g.value.kind)).toEqual(['adult', 'senior']);
    expect(c.children.length).toBe(2);
    expect(c.form.controls.postcode.value).toBe('TN15 6AA');
    expect(text()).toContain('full family of 4 membership');
    expect(text()).toContain('£2,350.00');
    expect(text()).toContain('£500.00');
    expect(text()).toContain('Nanny');
  });

  it('reads pastMember "false" and "true" as the strings they arrive as', async () => {
    const {c} = await setUp({...FAMILY, pastMember: 'true'});
    expect(c.costs?.entrance_fee).toBe(0);
  });

  it('needs a mobile and email for the primary member only, and the nanny only when there is one', async () => {
    const {c} = await setUp({...FAMILY, nanny: 'false'});

    expect(c.grownUps.at(0).get('email')?.hasError('required')).toBe(true);
    expect(c.grownUps.at(1).get('email')?.hasError('required')).toBe(false);
    expect(c.form.controls.nanny.valid).toBe(true);
  });

  it('checks each date of birth against the rate chosen in the calculator', async () => {
    const {c} = await setUp(FAMILY);
    const dateOfBirth = (group: number, years: number) => {
      const control = c.grownUps.at(group).get('dateOfBirth')!;
      control.setValue(bornYearsAgo(years));
      return c.message(control);
    };

    expect(dateOfBirth(0, 16)).toBe('Adult members are 18 or over.');
    expect(dateOfBirth(0, 30)).toBe('');
    expect(dateOfBirth(1, 60)).toContain('Senior members are 65 or over');
    c.children.at(0).get('dateOfBirth')!.setValue(bornYearsAgo(1));
    expect(c.message(c.children.at(0).get('dateOfBirth'))).toContain('Children under 3 are free');
  });

  it('lets under-3s be listed up to the household limit of four children', async () => {
    const {c} = await setUp({...FAMILY, children: '3'});

    expect(c.canAddInfant).toBe(true);
    c.addInfant();
    expect(c.canAddInfant).toBe(false);
    c.addInfant();
    expect(c.infants.length).toBe(1);
    c.removeInfant(0);
    expect(c.infants.length).toBe(0);
  });

  it('does not prepare the sheet until the form is complete', async () => {
    const {c, fixture, text} = await setUp(FAMILY);

    c.onSubmit();
    fixture.detectChanges();
    expect(c.application).toBeUndefined();
    expect(text()).toContain('Please correct the fields marked above.');
    expect(text()).toContain('Please agree to the club rules to apply.');
  });

  it('prepares a printable sheet with everything the club form asks for', async () => {
    const {c, fixture, text} = await setUp(FAMILY);
    const print = vi.spyOn(window, 'print').mockImplementation(() => undefined);

    fillIn(c);
    c.onSubmit();
    fixture.detectChanges();

    expect(c.application).toEqual(expect.objectContaining({membershipName: 'full family of 4', entranceFee: 500,
      annualCost: 2350, postcode: 'TN15 6AA', nanny: {name: 'Mary Poppins', dateOfBirth: bornYearsAgo(30)}}));
    expect(text()).toContain('Application for membership 2026');
    expect(text()).toContain('Ms Ada Lovelace');
    expect(text()).toContain('2 (senior)');
    expect(text()).toContain('Annabella King');
    expect(text()).toContain('CHARLES BABBAGE');
    expect(text()).toContain('I/We agree to abide by the club rules.');
    expect(text()).toContain('Please send no remittance');
    expect(text()).not.toContain('Prepare the form to print');

    (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('.intro .primary')!.click();
    expect(print).toHaveBeenCalled();

    c.edit();
    fixture.detectChanges();
    expect(c.grownUps.at(0).value.firstName).toBe('Ada');
    print.mockRestore();
  });
});
