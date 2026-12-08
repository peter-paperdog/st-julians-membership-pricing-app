import { FormControl } from '@angular/forms';
import { ukPostcodeValidator } from './ukPostcodeValidator';

describe('ukPostcodeValidator', () => {
  const check = (value: string | null) => ukPostcodeValidator(new FormControl(value));

  it('accepts full postcodes with or without the space, in any case', () => {
    for (const p of ['TN15 6AA', 'TN156AA', 'tn15 6aa', 'SW1A 1AA', 'M1 1AE', 'B33 8TH', ' TN15 6AA ']) {
      expect(check(p), p).toBeNull();
    }
  });

  it('rejects partial or malformed postcodes', () => {
    for (const p of ['TN15', 'TN15 6A', '156AA', 'TN15 6AAA', 'hello']) {
      expect(check(p), p).toEqual({invalidPostcode: true});
    }
  });

  it('leaves an empty field to the required validator', () => {
    expect(check('')).toBeNull();
    expect(check(null)).toBeNull();
  });
});
