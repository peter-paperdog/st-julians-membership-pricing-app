/**
 * St Julians membership prices and the rules that pick one. Plain TypeScript with no Angular
 * dependencies: the public calculator (Membership model) and the staff app's fee calculator both use it,
 * so a price change here reaches both.
 *
 * Amounts are whole pounds, as published for 2026: the Application Form 2026 (new members), and the
 * club's "Membership Renewal Fees 2026" and "Country Membership Fees 2026" pages (renewals, valid until
 * 31 January 2027, for payment in full before the membership expires).
 */

export type MembershipType = 'full' | 'social' | 'country';
export type MembershipCategory = 'individual' | 'couple' | 'family';

/** The club's location; distances are measured from here. */
export const CLUB_COORDINATES = {latitude: 51.251452, longitude: 0.182492};

/** Full members whose primary address is further than this (in a direct line) pay the country rate. */
export const COUNTRY_DISTANCE_MILES = 10;

/** Household limits, as offered by the calculator. */
export const MAX_GROWN_UPS = 2;
export const MAX_CHILDREN = 4;

interface PriceTable {
  /** An individual; a couple pays two of these (an adult with a child pays two adult prices). */
  individual: {adult: number; senior: number};
  /** By the number of people in the family. */
  family: Record<number, number>;
}

export const PRICES = {
  /** Paid once by new members. Seniors (65+) pay none; families pay one fee. */
  entrance_fee: {
    per_person: 200,
    family: 500,
  },
  /** The annual subscription for new members. */
  join: {
    full: {individual: {adult: 925, senior: 550}, family: {3: 2100, 4: 2350, 5: 2475, 6: 2575}},
    country: {individual: {adult: 800, senior: 480}, family: {3: 1790, 4: 1980, 5: 2080, 6: 2180}},
    social: {individual: {adult: 350, senior: 250}, family: {3: 850, 4: 1000, 5: 1075, 6: 1175}},
  } as Record<MembershipType, PriceTable>,
  /** The discounted subscription for existing members who renew in full before their membership expires. */
  renewal: {
    full: {individual: {adult: 795, senior: 490}, family: {3: 1820, 4: 2050, 5: 2165, 6: 2265}},
    country: {individual: {adult: 615, senior: 420}, family: {3: 1395, 4: 1560, 5: 1660, 6: 1760}},
    social: {individual: {adult: 275, senior: 215}, family: {3: 675, 4: 800, 5: 850, 6: 900}},
  } as Record<MembershipType, PriceTable>,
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

/** The annual subscription from a price table, or 0 for a household the club does not offer. */
function subscription(table: PriceTable | undefined, h: Household): number {
  if (!table) {
    return 0;
  }
  switch (membershipCategory(h)) {
    case 'individual':
    case 'couple':
      return (h.adults + h.children) * table.individual.adult + h.seniors * table.individual.senior;
    case 'family':
      return table.family[h.adults + h.seniors + h.children] ?? 0;
    default:
      return 0;
  }
}

/** The entrance fee a new member pays: none for past members or for seniors, one fee for a family. */
export function entranceFee(h: Household, pastMember: boolean): number {
  const category = membershipCategory(h);
  if (pastMember || !category) {
    return 0;
  }
  return category === 'family' ? PRICES.entrance_fee.family : (h.adults + h.children) * PRICES.entrance_fee.per_person;
}

/**
 * What a new member pays: the yearly price and the entrance fee (waived for past members). For country
 * memberships it also gives the full-membership price as *_original, shown as the price before the discount.
 *
 * @param type The effective type (see effectiveMembershipType).
 */
export function calculateCosts(type: string, h: Household, pastMember: boolean): Costs {
  const costs: Costs = {entrance_fee: entranceFee(h, pastMember), monthly_cost: 0, annual_cost: 0, monthly_cost_original: 0, annual_cost_original: 0};
  if (!PRICES.join[type as MembershipType]) {
    return costs;
  }
  costs.annual_cost = subscription(PRICES.join[type as MembershipType], h);
  if (type === 'country') {
    costs.annual_cost_original = subscription(PRICES.join.full, h);
  }
  costs.monthly_cost = costs.annual_cost / 12;
  if ((costs.annual_cost_original ?? 0) > 0) {
    costs.monthly_cost_original = (costs.annual_cost_original as number) / 12;
  }
  return costs;
}

/** The discounted renewal subscription for an existing member paying in full before expiry (no entrance fee). */
export function renewalCost(type: string, h: Household): number {
  return subscription(PRICES.renewal[type as MembershipType], h);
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
