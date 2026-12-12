import {ChangeDetectionStrategy, Component, ElementRef, OnInit} from '@angular/core';
import {ActivatedRoute, Params} from '@angular/router';
import {AbstractControl, FormArray, FormControl, FormGroup, ValidatorFn, Validators} from '@angular/forms';
import {Membership} from '../../models/membership';
import {Costs} from '../../models/costs';
import {ApplicantPerson, Application} from '../../models/application';
import {TitleService} from '../../services/title.service';
import {AppConfig} from '../../app-config';
import {MAX_CHILDREN, MAX_GROWN_UPS} from '../../pricing/membership-pricing';
import {ukPostcodeValidator} from '../../validators/ukPostcodeValidator';
import {ageBetween} from '../../validators/age';

type Kind = ApplicantPerson['kind'];

/** Who each kind of person is, and the age rule their date of birth must meet. */
const KINDS: Record<Kind, {label: string; min: number; max?: number; message: string}> = {
  adult: {label: 'adult, 18 or over', min: 18, message: 'Adult members are 18 or over.'},
  senior: {
    label: 'senior, 65 or over', min: 65,
    message: 'Senior members are 65 or over. Choose an adult instead in the calculator.',
  },
  child: {
    label: 'aged 3 or over', min: 3,
    message: 'Children under 3 are free: list them under "Children under 3" below instead.',
  },
  infant: {
    label: 'under 3, free', min: 0, max: 2,
    message: 'Children aged 3 or over need a place in the household: add them in the calculator.',
  },
};

const PHONE = /^\+?[0-9 ()-]{10,17}$/;

/**
 * The membership application. It is filled in from the household chosen in the calculator (the query params),
 * follows the club's paper form, and ends in a printable sheet that the applicant signs and sends to the Club
 * Secretary. Nothing is sent anywhere: the form holds the details only while the page is open.
 */
@Component({
  selector: 'app-application-form',
  templateUrl: './application-form.component.html',
  styleUrl: './application-form.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  standalone: false
})
export class ApplicationFormComponent implements OnInit {
  membership: Membership | undefined;
  costs: Costs | undefined;
  /** Set once the form is complete: the page then shows the sheet to print. */
  application: Application | undefined;
  submitted = false;
  readonly titles = ['Mr', 'Mrs', 'Ms', 'Miss', 'Mx', 'Dr'];
  readonly config = AppConfig;
  private calculatorPostcode = '';

  readonly form = new FormGroup({
    grownUps: new FormArray<FormGroup>([]),
    children: new FormArray<FormGroup>([]),
    infants: new FormArray<FormGroup>([]),
    nanny: new FormGroup({
      name: new FormControl('', {nonNullable: true}),
      dateOfBirth: new FormControl('', {nonNullable: true}),
    }),
    address: new FormControl('', {nonNullable: true, validators: Validators.required}),
    postcode: new FormControl('', {nonNullable: true, validators: [Validators.required, ukPostcodeValidator]}),
    proposer: new FormControl('', {nonNullable: true}),
    seconder: new FormControl('', {nonNullable: true}),
    agreeRules: new FormControl(false, {nonNullable: true, validators: Validators.requiredTrue}),
  });

  constructor(private route: ActivatedRoute, private titleService: TitleService, private host: ElementRef<HTMLElement>) {
  }

  get grownUps(): FormArray<FormGroup> {
    return this.form.controls.grownUps;
  }

  get children(): FormArray<FormGroup> {
    return this.form.controls.children;
  }

  get infants(): FormArray<FormGroup> {
    return this.form.controls.infants;
  }

  get canAddInfant(): boolean {
    return this.children.length + this.infants.length < MAX_CHILDREN;
  }

  /** The postcode was changed from the one the fees were worked out for, so the country rate may differ. */
  get postcodeChanged(): boolean {
    const tidy = (p: string) => p.replace(/\s/g, '').toUpperCase();
    return !!this.calculatorPostcode && this.form.controls.postcode.valid
      && tidy(this.form.controls.postcode.value) !== tidy(this.calculatorPostcode);
  }

  ngOnInit(): void {
    this.route.data.subscribe(data => this.titleService.changeTitle(data['title']));
    this.route.queryParams.subscribe(params => this.load(params));

    const postcode = this.form.controls.postcode;
    postcode.valueChanges.subscribe(value => {
      const tidy = value.toUpperCase().replace(/\s+/g, ' ').trimStart();
      if (tidy !== value) {
        postcode.setValue(tidy, {emitEvent: false});
      }
    });
  }

  kindLabel(kind: Kind): string {
    return KINDS[kind].label;
  }

  addInfant(): void {
    if (this.canAddInfant) {
      this.infants.push(this.person('infant', false));
    }
  }

  removeInfant(index: number): void {
    this.infants.removeAt(index);
  }

  /** The message for a field's first error, for its mat-error. */
  message(control: AbstractControl | null): string {
    const errors = control?.errors ?? {};
    if (errors['required']) {
      return 'Required.';
    }
    if (errors['age']) {
      return errors['age'];
    }
    if (errors['futureDate']) {
      return 'A date of birth cannot be in the future.';
    }
    if (errors['date']) {
      return 'Check the date.';
    }
    if (errors['email']) {
      return 'Enter an email address, for example name@example.com.';
    }
    if (errors['pattern']) {
      return 'Enter a phone number, for example 07700 900123.';
    }
    if (errors['invalidPostcode']) {
      return 'Enter a full UK postcode, for example TN15 6AA.';
    }
    return '';
  }

  onSubmit(): void {
    this.submitted = true;
    this.form.markAllAsTouched();
    if (this.form.invalid || !this.membership || !this.costs) {
      this.focusFirstError();
      return;
    }
    const value = this.form.getRawValue();
    const people = (array: FormArray<FormGroup>) => array.getRawValue() as ApplicantPerson[];
    this.application = {
      membershipName: this.membership.name ?? '',
      entranceFee: this.costs.entrance_fee,
      annualCost: this.costs.annual_cost,
      annualCostOriginal: this.costs.annual_cost_original,
      pastMember: this.membership.past_member,
      grownUps: people(this.grownUps),
      children: people(this.children),
      infants: people(this.infants),
      nanny: this.membership.nanny ? value.nanny : undefined,
      address: value.address.trim(),
      postcode: value.postcode.trim(),
      proposer: value.proposer.trim(),
      seconder: value.seconder.trim(),
    };
    this.host.nativeElement.scrollIntoView?.();
  }

  /** Back from the sheet to the form, with everything still filled in. */
  edit(): void {
    this.application = undefined;
  }

  print(): void {
    window.print();
  }

  /**
   * Builds the form from the calculator's query params. They arrive as strings; a household the calculator
   * does not offer (or no params at all) leaves `membership` unset, and the page sends people to the calculator.
   */
  private load(params: Params): void {
    const count = (name: string) => Number(params[name] ?? NaN);
    const [adults, seniors, children] = [count('adults'), count('seniors'), count('children')];
    const type = params['membership_type'];
    const valid = (type === 'full' || type === 'social')
      && [adults, seniors, children].every(n => Number.isInteger(n) && n >= 0)
      && adults + seniors >= 1 && adults + seniors <= MAX_GROWN_UPS && children <= MAX_CHILDREN;

    this.application = undefined;
    for (const array of [this.grownUps, this.children, this.infants]) {
      array.clear();
    }
    if (!valid) {
      this.membership = this.costs = undefined;
      return;
    }

    const distance = Number.parseFloat(params['distance']);
    this.calculatorPostcode = String(params['postcode'] ?? '');
    this.membership = new Membership(this.calculatorPostcode, Number.isFinite(distance) ? distance : undefined, type,
      adults, seniors, children, params['pastMember'] === 'true');
    this.membership.nanny = children > 0 && params['nanny'] === 'true';
    this.costs = this.membership.getCosts();

    for (let i = 0; i < adults; i++) {
      this.grownUps.push(this.person('adult', i === 0));
    }
    for (let i = 0; i < seniors; i++) {
      this.grownUps.push(this.person('senior', adults === 0 && i === 0));
    }
    for (let i = 0; i < children; i++) {
      this.children.push(this.person('child', false));
    }

    const nanny = this.form.controls.nanny.controls;
    nanny.name.setValidators(this.membership.nanny ? Validators.required : null);
    nanny.dateOfBirth.setValidators(this.membership.nanny ? [Validators.required, ageBetween(0, undefined, '')] : null);
    nanny.name.updateValueAndValidity();
    nanny.dateOfBirth.updateValueAndValidity();
    this.form.controls.postcode.setValue(this.calculatorPostcode);
  }

  /** The primary member must give a mobile and an email so the Club Secretary can reach them. */
  private person(kind: Kind, primary: boolean): FormGroup {
    const grownUp = kind === 'adult' || kind === 'senior';
    const rule = KINDS[kind];
    const required = (validators: ValidatorFn[]) => (primary ? [Validators.required, ...validators] : validators);
    return new FormGroup({
      kind: new FormControl(kind),
      title: new FormControl('', grownUp ? Validators.required : null),
      firstName: new FormControl('', Validators.required),
      lastName: new FormControl('', Validators.required),
      dateOfBirth: new FormControl('', [Validators.required, ageBetween(rule.min, rule.max, rule.message)]),
      mobile: new FormControl('', grownUp ? required([Validators.pattern(PHONE)]) : null),
      email: new FormControl('', grownUp ? required([Validators.email]) : null),
    });
  }

  private focusFirstError(): void {
    const first = this.host.nativeElement.querySelector<HTMLElement>(
      'input.ng-invalid, textarea.ng-invalid, mat-select.ng-invalid, mat-checkbox.ng-invalid input');
    first?.focus();
  }
}
