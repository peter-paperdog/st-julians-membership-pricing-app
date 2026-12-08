/**
 * St Julians membership prices and the rules that pick one. Plain TypeScript with no Angular
 * dependencies: the public calculator (Membership model) and the staff app's fee calculator both use it,
 * so a price change here reaches both.
 *
 * Amounts are whole pounds, as published.
 */

export type MembershipType = 'full' | 'social' | 'country';
export type MembershipCategory = 'individual' | 'couple' | 'family';

/** The club's location; distances are measured from here. */
export const CLUB_COORDINATES = {latitude: 51.251452, longitude: 0.182492};

/** Full members living further than this get the country rate instead. */
export const COUNTRY_DISTANCE_MILES = 12.5;

/** Household limits, as offered by the calculator. */
export const MAX_GROWN_UPS = 2;
export const MAX_CHILDREN = 4;

export const PRICES = {
  entrance_fee: {
    individual: 200,
    couple: 400,
    family: 500,
  },
  memberships: {
    full: {
      individual: {adult: 775, senior: 480},
      family: {3: 1800, 4: 2050, 5: 2200, 6: 2350} as Record<number, number>,
    },
    country: {
      individual: {adult: 575, senior: 410},
      family: {3: 1310, 4: 1470, 5: 1630, 6: 1790} as Record<number, number>,
    },
    social: {
      individual: {adult: 250, senior: 200},
      family: {3: 600, 4: 700, 5: 750, 6: 800} as Record<number, number>,
    },
  },
};

export interface Household {
  adults: number;
  seniors: number;
  children: number;
}

export interface Costs {
  entrance_fee: number;
  monthly_cost: number;
  annual_cost: number;
  monthly_cost_original?: number;
  annual_cost_original?: number;
}

/**
 * 1 person = individual; 2 people = couple (two grown-ups, or one plus one child); 3 or more = family.
 */
export function membershipCategory(h: Household): MembershipCategory | undefined {
  const total = h.adults + h.seniors + h.children;
  if (total > 2) {
    return 'family';
  }
  if (h.adults + h.seniors === 2 || (total === 2 && h.children === 1)) {
    return 'couple';
  }
  if (total === 1) {
    return 'individual';
  }
  return undefined;
}

/** Full membership becomes country membership beyond COUNTRY_DISTANCE_MILES. */
export function effectiveMembershipType(type: string, distanceMiles: number | undefined): string {
  return type === 'full' && distanceMiles !== undefined && distanceMiles > COUNTRY_DISTANCE_MILES ? 'country' : type;
}

/** "country couple", "full family of 4". */
export function membershipName(type: string, h: Household): string {
  const category = membershipCategory(h);
  const name = `${type} ${category}`;
  return category === 'family' ? `${name} of ${h.adults + h.seniors + h.children}` : name;
}

/**
 * The yearly price and the entrance fee (waived for past members). For country memberships it also gives
 * the full-membership price as *_original, shown as the price before the discount.
 *
 * @param type The effective type (see effectiveMembershipType).
 */
export function calculateCosts(type: string, h: Household, pastMember: boolean): Costs {
  const category = membershipCategory(h);
  const costs: Costs = {entrance_fee: 0, monthly_cost: 0, annual_cost: 0, monthly_cost_original: 0, annual_cost_original: 0};

  if (!pastMember && category) {
    costs.entrance_fee = PRICES.entrance_fee[category];
  }

  const memberships = PRICES.memberships;
  const prices = memberships[type as MembershipType];
  const full = memberships.full;
  if (!prices) {
    return costs;
  }

  switch (category) {
    case 'individual':
      if (h.adults) {
        costs.annual_cost = prices.individual.adult;
      } else if (h.seniors) {
        costs.annual_cost = prices.individual.senior;
      }
      if (type === 'country') {
        if (h.adults) {
          costs.annual_cost_original = full.individual.adult;
        } else if (h.seniors) {
          costs.annual_cost_original = full.individual.senior;
        }
      }
      break;
    case 'couple':
      costs.annual_cost = (h.adults + h.children) * prices.individual.adult + h.seniors * prices.individual.senior;
      if (type === 'country') {
        costs.annual_cost_original = (h.adults + h.children) * full.individual.adult + h.seniors * full.individual.senior;
      }
      break;
    case 'family':
      costs.annual_cost = prices.family[h.adults + h.seniors + h.children];
      if (type === 'country') {
        costs.annual_cost_original = full.family[h.adults + h.seniors + h.children];
      }
      break;
  }

  costs.monthly_cost = costs.annual_cost / 12;
  if ((costs.annual_cost_original ?? 0) > 0) {
    costs.monthly_cost_original = (costs.annual_cost_original as number) / 12;
  }
  return costs;
}

/** Great-circle distance in miles. */
export function haversineMiles(lat1: number, lon1: number, lat2: number, lon2: number): number {
  const toRadians = (degree: number) => degree * (Math.PI / 180);
  const R = 3959; // Earth's radius in miles
  const dLat = toRadians(lat2 - lat1);
  const dLon = toRadians(lon2 - lon1);
  const a = Math.sin(dLat / 2) * Math.sin(dLat / 2)
    + Math.cos(toRadians(lat1)) * Math.cos(toRadians(lat2)) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

/** Miles from the club, rounded to two decimals as the calculator shows it. */
export function milesFromClub(latitude: number, longitude: number): number {
  return Number(haversineMiles(CLUB_COORDINATES.latitude, CLUB_COORDINATES.longitude, latitude, longitude).toFixed(2));
}

export const UK_POSTCODE = /^([A-Z]{1,2}[0-9][A-Z0-9]?) ?[0-9][A-Z]{2}$/i;
