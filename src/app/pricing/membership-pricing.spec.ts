import {Membership} from '../models/membership';
import {calculateCosts, effectiveMembershipType, membershipName, milesFromClub} from './membership-pricing';
import {PRICED_HOUSEHOLDS} from './membership-pricing.fixture';

describe('membership pricing', () => {
  it('prices every household the calculator offers as before', () => {
    const rows: string[] = [];
    for (const type of ['full', 'social']) {
      for (const distance of [3, 30]) {
        for (let a = 0; a <= 2; a++) {
          for (let s = 0; s <= 2 - a; s++) {
            if (a + s === 0) {
              continue;
            }
            for (let c = 0; c <= 4; c++) {
              for (const past of [false, true]) {
                const h = {adults: a, seniors: s, children: c};
                const effective = effectiveMembershipType(type, distance);
                const k = calculateCosts(effective, h, past);
                rows.push(`${type}/${distance}/${a}${s}${c}/${past ? 'p' : 'n'}=${membershipName(effective, h)}:${k.annual_cost}:${k.entrance_fee}:${k.annual_cost_original ?? 0}`);
              }
            }
          }
        }
      }
    }
    expect(rows).toEqual(PRICED_HOUSEHOLDS);
  });

  it('keeps the Membership model on the shared prices', () => {
    const m = new Membership('TN15 6AA', 30, 'full', 2, 0, 1, false);
    expect(m.membership_type).toBe('country');
    expect(m.name).toBe('country family of 3');
    expect(m.getCosts()).toEqual(calculateCosts('country', {adults: 2, seniors: 0, children: 1}, false));
  });

  it('prices the published examples', () => {
    expect(calculateCosts('full', {adults: 2, seniors: 0, children: 0}, false)).toEqual(jasmine.objectContaining({annual_cost: 1550, entrance_fee: 400}));
    expect(calculateCosts('country', {adults: 1, seniors: 0, children: 0}, true))
      .toEqual(jasmine.objectContaining({annual_cost: 575, annual_cost_original: 775, entrance_fee: 0}));
    expect(calculateCosts('social', {adults: 1, seniors: 1, children: 2}, false)).toEqual(jasmine.objectContaining({annual_cost: 700, entrance_fee: 500}));
  });

  it('turns full into country beyond 12.5 miles only', () => {
    expect(effectiveMembershipType('full', 12.5)).toBe('full');
    expect(effectiveMembershipType('full', 12.51)).toBe('country');
    expect(effectiveMembershipType('social', 40)).toBe('social');
    expect(milesFromClub(51.251452, 0.182492)).toBe(0);
  });
});
