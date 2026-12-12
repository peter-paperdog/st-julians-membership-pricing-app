import {Costs} from "./costs";
import {Household, calculateCosts, effectiveMembershipType, membershipCategory, membershipName} from "../pricing/membership-pricing";

export class Membership {
  get nanny(): boolean | undefined {
    return this._nanny;
  }

  set nanny(value: boolean | undefined) {
    this._nanny = value;
  }

  get past_member(): boolean {
    return this._past_member;
  }

  public set past_member(value: boolean) {
    this._past_member = value;
  }

  name: string | undefined;
  membership_type: string;
  category: 'individual' | 'couple' | 'family' | undefined;
  distance: number | undefined;
  adults: number;
  seniors: number;
  children: number;
  postcode: string;
  private _nanny: boolean | undefined;
  private _past_member: boolean;

  constructor(postcode: string, distance: number | undefined, membership_type: string, adults: number, seniors: number, children: number, past_member: boolean) {
    this.postcode = postcode;
    this.adults = adults;
    this.seniors = seniors;
    this.children = children;
    this.membership_type = membership_type;
    this._past_member = past_member;
    this.initMembershipType(membership_type, distance);
    this.initCategory();
    this.initName();
  }

  private get household(): Household {
    return {adults: this.adults, seniors: this.seniors, children: this.children};
  }

  private initCategory() {
    this.category = membershipCategory(this.household);
  }

  private initMembershipType(membership_type: string, distance: number | undefined) {
    this.distance = distance;
    this.membership_type = effectiveMembershipType(membership_type, distance);
  }

  private initName() {
    this.name = membershipName(this.membership_type, this.household);
  }

  /** Prices live in pricing/membership-pricing.ts, shared with the staff app's fee calculator. */
  public getCosts(): Costs {
    return calculateCosts(this.membership_type, this.household, this._past_member);
  }

  public getOrdinalSuffix(i: number): string {
    const j = i % 10, k = i % 100;
    if (j == 1 && k != 11) {
      return i + "st";
    }
    if (j == 2 && k != 12) {
      return i + "nd";
    }
    if (j == 3 && k != 13) {
      return i + "rd";
    }
    return i + "th";
  }
}
