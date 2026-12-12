/** One person on the application, as the form collects them. Dates are ISO (yyyy-mm-dd). */
export interface ApplicantPerson {
  kind: 'adult' | 'senior' | 'child' | 'infant';
  title: string;
  firstName: string;
  lastName: string;
  dateOfBirth: string;
  mobile: string;
  email: string;
}

/**
 * A completed application, ready to print. Nothing is sent or stored: the applicant prints it, signs it and
 * sends it to the Club Secretary, as with the club's paper form.
 */
export interface Application {
  membershipName: string;
  entranceFee: number;
  annualCost: number;
  /** The full-membership price, shown struck through, when the country rate applies. */
  annualCostOriginal?: number;
  pastMember: boolean;
  grownUps: ApplicantPerson[];
  children: ApplicantPerson[];
  /** Children under 3: free, but the club asks for them to be listed. */
  infants: ApplicantPerson[];
  nanny?: {name: string; dateOfBirth: string};
  address: string;
  postcode: string;
  proposer: string;
  seconder: string;
}
