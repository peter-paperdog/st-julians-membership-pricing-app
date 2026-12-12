import {AbstractControl, ValidationErrors} from '@angular/forms';

/** A full UK postcode, with or without the space; spaces around it are ignored. Empty is left to `required`. */
export function ukPostcodeValidator(control: AbstractControl): ValidationErrors | null {
  const regex = /^([A-Z]{1,2}[0-9][A-Z0-9]?) ?[0-9][A-Z]{2}$/i;
  const value = String(control.value ?? '').trim();
  if (!value) {
    return null;
  }
  const valid = regex.test(value);
  return valid ? null : { invalidPostcode: true };
}
