import {Component, EventEmitter, Input, Output, inject, signal, ChangeDetectionStrategy} from '@angular/core';
import {HttpClient} from '@angular/common/http';
import {FormsModule} from '@angular/forms';
import {
  COUNTRY_DISTANCE_MILES, MAX_CHILDREN, MAX_GROWN_UPS, UK_POSTCODE, calculateCosts, effectiveMembershipType, membershipName,
  milesFromClub, renewalCost,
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
 * don't have to look them up. A renewal paid in full before the membership expires gets the renewal
 * price; one paid after it pays the full yearly rate. New members also pay the entrance fee unless they
 * were members before.
 */
@Component({
  selector: 'stj-fee-calculator',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.Eager,
  template: `
    <section class="stj-panel" aria-labelledby="stj-fee-title">
      <h3 id="stj-fee-title">Work out the {{ isNew ? 'new membership' : 'renewal' }} fee</h3>

      <div class="stj-fields">
        <div class="stj-field">
          <label for="stj-fee-type">Membership</label>
          <select id="stj-fee-type" name="fee_type" [(ngModel)]="type">
            <option value="full">Full</option>
            <option value="social">Social</option>
          </select>
        </div>
        <div class="stj-field">
          <label for="stj-fee-adults">Adults <span class="stj-sub-inline">18–64</span></label>
          <select id="stj-fee-adults" name="fee_adults" [(ngModel)]="adults">@for (n of grownUps; track n) { <option [ngValue]="n">{{ n }}</option> }</select>
        </div>
        <div class="stj-field">
          <label for="stj-fee-seniors">Seniors <span class="stj-sub-inline">65+</span></label>
          <select id="stj-fee-seniors" name="fee_seniors" [(ngModel)]="seniors">@for (n of grownUps; track n) { <option [ngValue]="n">{{ n }}</option> }</select>
        </div>
        <div class="stj-field">
          <label for="stj-fee-children">Children <span class="stj-sub-inline">3–17</span></label>
          <select id="stj-fee-children" name="fee_children" [(ngModel)]="children">@for (n of kids; track n) { <option [ngValue]="n">{{ n }}</option> }</select>
        </div>
      </div>
      <p class="stj-muted stj-fee-note">Children under 3 are free: don't count them.</p>

      @if (type === 'full') {
        <div class="stj-option">
          <label><input type="checkbox" name="fee_country" [(ngModel)]="country">
            Country rate: lives more than {{ countryMiles }} miles from the club</label>
          <div class="stj-inline stj-option-detail">
            <label for="stj-fee-postcode" class="stj-muted">Not sure? Check the postcode</label>
            <input id="stj-fee-postcode" type="text" name="fee_postcode" [(ngModel)]="postcode" placeholder="e.g. TN15 6AA"
                   autocomplete="off" class="stj-postcode" (keydown.enter)="lookUp(); $event.preventDefault()">
            <button type="button" class="button" (click)="lookUp()" [disabled]="looking()">{{ looking() ? 'Checking…' : 'Check distance' }}</button>
          </div>
          @if (distanceNote(); as d) { <p class="description stj-option-detail" role="status">{{ d }}</p> }
        </div>
      }
      @if (isNew) {
        <div class="stj-option">
          <label><input type="checkbox" name="fee_past" [(ngModel)]="pastMember"> Past member: no entrance fee</label>
        </div>
      } @else {
        <div class="stj-option">
          <label><input type="checkbox" name="fee_late" [(ngModel)]="latePayment"> Paying after the membership expiry date: full yearly rate</label>
        </div>
      }

      @if (breakdown(); as b) {
        <div class="stj-breakdown">
          <div class="stj-breakdown-row">
            <span>{{ capitalise(b.name) }}, yearly
              @if (b.annualOriginal) { <span class="stj-muted">(full rate {{ pounds(b.annualOriginal * 100) }})</span> }</span>
            <span class="stj-amount">{{ pounds(b.annual * 100) }}</span>
          </div>
          @if (isNew) {
            <div class="stj-breakdown-row">
              <span>Entrance fee</span>
              <span class="stj-amount">{{ b.entrance ? pounds(b.entrance * 100) : 'None' }}</span>
            </div>
          }
          <div class="stj-breakdown-row stj-breakdown-total">
            <span>To pay</span>
            <span class="stj-amount">{{ pounds(b.total * 100) }}</span>
          </div>
        </div>
        <div class="stj-actions">
          <button type="button" class="button button-primary" (click)="use(b)">Use {{ pounds(b.total * 100) }}</button>
          <button type="button" class="button" (click)="closed.emit()">Close</button>
        </div>
      } @else {
        <p class="stj-field-error">Choose one or two adults or seniors (and up to {{ maxChildren }} children).</p>
        <div class="stj-actions"><button type="button" class="button" (click)="closed.emit()">Close</button></div>
      }
    </section>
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
  latePayment = false;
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
    const renewal = !this.isNew && !this.latePayment;
    const annual = renewal ? renewalCost(type, household) : costs.annual_cost;
    if (!annual) {
      return null;
    }
    let annualOriginal = costs.annual_cost_original ?? 0;
    if (renewal && type === 'country') {
      annualOriginal = renewalCost('full', household);
    }
    return {
      name: membershipName(type, household),
      annual,
      annualOriginal,
      entrance: costs.entrance_fee,
      total: annual + costs.entrance_fee,
    };
  }

  use(b: Breakdown): void {
    let basis = `${this.capitalise(b.name)}: ${pounds(b.annual * 100)} a year`;
    if (!this.isNew) {
      basis += this.latePayment ? ' (renewed after expiry, full rate)' : ' (renewal price)';
    } else {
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
