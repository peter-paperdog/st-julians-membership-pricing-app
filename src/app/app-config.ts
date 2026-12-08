import {CLUB_COORDINATES} from './pricing/membership-pricing';

export const AppConfig = {
  baseCoordinates: CLUB_COORDINATES,
  /** The club's printable application form; update it with each year's form. */
  applicationFormPdf: 'https://www.stjulians.co.uk/wp-content/uploads/2026/02/Application-Form-2026.pdf',
  clubRulesUrl: 'https://www.stjulians.co.uk/club-rules/',
  privacyPolicyUrl: 'https://www.stjulians.co.uk/privacy-policy/',
  clubSecretaryEmail: 'ClubSecretary@stjulians.co.uk',
  clubAddress: 'St Julians Club, St Julians, Sevenoaks, Kent, TN15 0RX',
  /** The year of the prices in pricing/membership-pricing.ts and of the application form above. */
  priceYear: 2026,
};
