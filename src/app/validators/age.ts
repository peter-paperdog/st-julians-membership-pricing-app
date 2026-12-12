import {AbstractControl, ValidationErrors, ValidatorFn} from '@angular/forms';

/** Whole years from an ISO date (yyyy-mm-dd, as a date input gives it) to `today`; null when it is not a date. */
export function ageInYears(isoDate: string, today = new Date()): number | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate);
  if (!match) {
    return null;
  }
  const [year, month, day] = [Number(match[1]), Number(match[2]), Number(match[3])];
  const beforeBirthday = today.getMonth() + 1 < month || (today.getMonth() + 1 === month && today.getDate() < day);
  return today.getFullYear() - year - (beforeBirthday ? 1 : 0);
}

/**
 * A date of birth whose age today is at least `min` (and at most `max`, when given). `message` explains the
 * age rule; the date itself being in the future or not a plausible date gives its own error. Empty is left to
 * `required`.
 */
export function ageBetween(min: number, max: number | undefined, message: string): ValidatorFn {
  return (control: AbstractControl): ValidationErrors | null => {
    if (!control.value) {
      return null;
    }
    const age = ageInYears(String(control.value));
    if (age === null || age > 120) {
      return {date: true};
    }
    if (age < 0) {
      return {futureDate: true};
    }
    return age < min || (max !== undefined && age > max) ? {age: message} : null;
  };
}
