import {Membership} from '../models/membership';
import {calculateCosts, effectiveMembershipType, entranceFee, Household, membershipName, milesFromClub, renewalCost} from './membership-pricing';
import {PRICED_HOUSEHOLDS} from './membership-pricing.fixture';

/** The rows of the club's 2026 tables, in their order: individual adult, individual senior, couple, couple (senior), family of 3–6. */
const HOUSEHOLDS: Household[] = [
  {adults: 1, seniors: 0, children: 0},
  {adults: 0, seniors: 1, children: 0},
  {adults: 2, seniors: 0, children: 0},
  {adults: 0, seniors: 2, children: 0},
  {adults: 2, seniors: 0, children: 1},
  {adults: 2, seniors: 0, children: 2},
  {adults: 2, seniors: 0, children: 3},
  {adults: 2, seniors: 0, children: 4},
];

/** Copied from the Application Form 2026 and the club's 2026 fee pages, not from the code. */
const PUBLISHED = {
  join: {
    full: [925, 550, 1850, 1100, 2100, 2350, 2475, 2575],
    country: [800, 480, 1600, 960, 1790, 1980, 2080, 2180],
    social: [350, 250, 700, 500, 850, 1000, 1075, 1175],
  },
  renewal: {
    full: [795, 490, 1590, 980, 1820, 2050, 2165, 2265],
    country: [615, 420, 1230, 840, 1395, 1560, 1660, 1760],
    social: [275, 215, 550, 430, 675, 800, 850, 900],
  },
  entrance: [200, 0, 400, 0, 500, 500, 500, 500],
};

describe('membership pricing', () => {
  it('charges new members the published 2026 subscriptions and entrance fees', () => {
    for (const type of ['full', 'country', 'social'] as const) {
      HOUSEHOLDS.forEach((h, i) => {
        const costs = calculateCosts(type, h, false);
        expect(costs.annual_cost, `${type} ${membershipName(type, h)}`).toBe(PUBLISHED.join[type][i]);
        expect(costs.entrance_fee, `${type} ${membershipName(type, h)} entrance`).toBe(PUBLISHED.entrance[i]);
      });
    }
  });

  it('charges renewing members the published 2026 renewal fees', () => {
    for (const type of ['full', 'country', 'social'] as const) {
      HOUSEHOLDS.forEach((h, i) => expect(renewalCost(type, h), `${type} ${membershipName(type, h)}`).toBe(PUBLISHED.renewal[type][i]));
    }
  });

  it('counts an adult with one child as a couple, and waives the entrance fee for past members', () => {
    expect(membershipName('full', {adults: 1, seniors: 0, children: 1})).toBe('full couple');
    expect(calculateCosts('full', {adults: 1, seniors: 0, children: 1}, false)).toEqual(expect.objectContaining({annual_cost: 1850, entrance_fee: 400}));
    expect(entranceFee({adults: 2, seniors: 0, children: 2}, true)).toBe(0);
  });

  it('shows the full price as the price before the country discount', () => {
    expect(calculateCosts('country', {adults: 2, seniors: 0, children: 2}, true))
      .toEqual(expect.objectContaining({annual_cost: 1980, annual_cost_original: 2350, entrance_fee: 0}));
  });

  it('prices every household the calculator offers as pinned', () => {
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

  it('turns full into country beyond 10 miles only', () => {
    expect(effectiveMembershipType('full', 10)).toBe('full');
    expect(effectiveMembershipType('full', 10.01)).toBe('country');
    expect(effectiveMembershipType('social', 40)).toBe('social');
    expect(milesFromClub(51.251452, 0.182492)).toBe(0);
  });
});
