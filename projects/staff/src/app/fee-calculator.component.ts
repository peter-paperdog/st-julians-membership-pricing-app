import {Component, EventEmitter, Input, Output, inject, signal} from '@angular/core';
import {HttpClient} from '@angular/common/http';
import {FormsModule} from '@angular/forms';
import {
  COUNTRY_DISTANCE_MILES, MAX_CHILDREN, MAX_GROWN_UPS, UK_POSTCODE, calculateCosts, effectiveMembershipType, membershipName,
  milesFromClub,
} from '../../../../src/app/pricing/membership-pricing';
import {pounds} from './format';

export interface FeeResult {
  /** Pounds with two decimals, for the amount field. */
  amount: string;
  /** What the amount is made of, e.g. "Country couple: £1,150.00 a year + £400.00 entrance fee". */
  basis: string;
}

interface Breakdown {
  name: string;
  annual: number;
  annualOriginal: number;
  entrance: number;
  total: number;
}

/**
 * Works out a membership fee with the same prices as the public calculator (src/app/pricing), so staff
 * don't have to look them up. Renewals pay the yearly price; new members also pay the entrance fee
 * unless they were members before.
 */
@Component({
  selector: 'stj-fee-calculator',
  standalone: true,
  imports: [FormsModule],
  template: `
    <div class="stj-confirm stj-fee">
      <p><strong>Work out the {{ isNew ? 'new membership' : 'renewal' }} fee</strong></p>
      <p>
        <label>Membership
          <select name="fee_type" [(ngModel)]="type">
            <option value="full">Full</option>
            <option value="social">Social</option>
          </select>
        </label>
        <label>Adults <select name="fee_adults" [(ngModel)]="adults">@for (n of grownUps; track n) { <option [ngValue]="n">{{ n }}</option> }</select></label>
        <label>Seniors <select name="fee_seniors" [(ngModel)]="seniors">@for (n of grownUps; track n) { <option [ngValue]="n">{{ n }}</option> }</select></label>
        <label>Children <select name="fee_children" [(ngModel)]="children">@for (n of kids; track n) { <option [ngValue]="n">{{ n }}</option> }</select></label>
      </p>
      @if (type === 'full') {
        <p>
          <label><input type="checkbox" name="fee_country" [(ngModel)]="country">
            Lives more than {{ countryMiles }} miles from the club (country rate)</label>
          <span class="stj-fee-postcode">
            <input name="fee_postcode" [(ngModel)]="postcode" placeholder="Postcode" aria-label="Member's postcode" autocomplete="off" style="width: 8em">
            <button type="button" class="button" (click)="lookUp()" [disabled]="looking()">Check distance</button>
          </span>
        </p>
        @if (distanceNote(); as d) { <p class="description">{{ d }}</p> }
      }
      @if (isNew) {
        <p><label><input type="checkbox" name="fee_past" [(ngModel)]="pastMember"> Past member (no entrance fee)</label></p>
      }

      @if (breakdown(); as b) {
        <table class="stj-summary">
          <tr><th>Membership</th><td>{{ capitalise(b.name) }}</td></tr>
          <tr><th>Yearly price</th><td>{{ pounds(b.annual * 100) }}
            @if (b.annualOriginal) { <span class="stj-muted">(full rate {{ pounds(b.annualOriginal * 100) }})</span> }</td></tr>
          @if (isNew) { <tr><th>Entrance fee</th><td>{{ b.entrance ? pounds(b.entrance * 100) : 'None (past member)' }}</td></tr> }
          <tr><th>To pay</th><td><strong>{{ pounds(b.total * 100) }}</strong></td></tr>
        </table>
        <div class="stj-actions">
          <button type="button" class="button button-primary" (click)="use(b)">Use {{ pounds(b.total * 100) }}</button>
          <button type="button" class="button" (click)="closed.emit()">Close</button>
        </div>
      } @else {
        <p class="stj-field-error">Choose one or two adults or seniors (and up to {{ maxChildren }} children).</p>
        <div class="stj-actions"><button type="button" class="button" (click)="closed.emit()">Close</button></div>
      }
    </div>
  `,
})
export class FeeCalculatorComponent {
  @Input({required: true}) requestType!: string;
  @Output() readonly used = new EventEmitter<FeeResult>();
  @Output() readonly closed = new EventEmitter<void>();

  private readonly http = inject(HttpClient);

  type: 'full' | 'social' = 'full';
  adults = 1;
  seniors = 0;
  children = 0;
  country = false;
  pastMember = false;
  postcode = '';
  readonly looking = signal(false);
  readonly distanceNote = signal<string | null>(null);

  readonly grownUps = Array.from({length: MAX_GROWN_UPS + 1}, (_, i) => i);
  readonly kids = Array.from({length: MAX_CHILDREN + 1}, (_, i) => i);
  readonly countryMiles = COUNTRY_DISTANCE_MILES;
  readonly maxChildren = MAX_CHILDREN;
  readonly pounds = pounds;

  get isNew(): boolean {
    return this.requestType === 'new_membership';
  }

  breakdown(): Breakdown | null {
    const grownUps = this.adults + this.seniors;
    if (grownUps < 1 || grownUps > MAX_GROWN_UPS || this.children < 0 || this.children > MAX_CHILDREN) {
      return null;
    }
    const household = {adults: this.adults, seniors: this.seniors, children: this.children};
    // The shared rule turns full into country beyond the limit; any distance over it will do.
    const type = effectiveMembershipType(this.type, this.type === 'full' && this.country ? COUNTRY_DISTANCE_MILES + 1 : 0);
    const costs = calculateCosts(type, household, !this.isNew || this.pastMember);
    if (!costs.annual_cost) {
      return null;
    }
    return {
      name: membershipName(type, household),
      annual: costs.annual_cost,
      annualOriginal: costs.annual_cost_original ?? 0,
      entrance: costs.entrance_fee,
      total: costs.annual_cost + costs.entrance_fee,
    };
  }

  use(b: Breakdown): void {
    let basis = `${this.capitalise(b.name)}: ${pounds(b.annual * 100)} a year`;
    if (this.isNew) {
      basis += b.entrance ? ` + ${pounds(b.entrance * 100)} entrance fee` : ' (past member, no entrance fee)';
    }
    this.used.emit({amount: b.total.toFixed(2), basis});
  }

  /** Looks the postcode up at postcodes.io (as the public calculator does) and sets the country rate. */
  lookUp(): void {
    const postcode = this.postcode.trim().toUpperCase();
    if (!UK_POSTCODE.test(postcode)) {
      this.distanceNote.set('Enter a full UK postcode, e.g. TN15 6AA.');
      return;
    }
    this.looking.set(true);
    this.http.get<{result: {latitude: number | null; longitude: number | null}}>(
      'https://api.postcodes.io/postcodes/' + encodeURIComponent(postcode)).subscribe({
      next: res => {
        this.looking.set(false);
        const {latitude, longitude} = res.result;
        if (latitude === null || longitude === null) {
          this.distanceNote.set(`${postcode} has no location on record: decide the rate yourself.`);
          return;
        }
        const miles = milesFromClub(latitude, longitude);
        this.country = miles > COUNTRY_DISTANCE_MILES;
        this.distanceNote.set(`${postcode} is ${miles} miles from the club: ${this.country ? 'country' : 'full'} rate.`);
      },
      error: () => {
        this.looking.set(false);
        this.distanceNote.set(`Could not look up ${postcode}. Check it, or tick the box yourself.`);
      },
    });
  }

  capitalise(s: string): string {
    return s.charAt(0).toUpperCase() + s.slice(1);
  }
}
