import {FormControl} from '@angular/forms';
import {ageBetween, ageInYears} from './age';

describe('ageInYears', () => {
  const today = new Date(2026, 11, 8); // 8 December 2026

  it('counts a birthday only once it has come', () => {
    expect(ageInYears('2008-12-08', today)).toBe(18);
    expect(ageInYears('2008-12-09', today)).toBe(17);
    expect(ageInYears('1961-01-31', today)).toBe(65);
  });

  it('is negative for a date still to come and null for anything else', () => {
    expect(ageInYears('2026-12-25', today)).toBe(-1);
    expect(ageInYears('08/12/2008', today)).toBeNull();
  });
});

describe('ageBetween', () => {
  const yearsAgo = (years: number) => `${new Date().getFullYear() - years}-01-01`;
  const check = (value: string) => new FormControl(value, ageBetween(18, 64, 'Adults are 18 to 64.')).errors;

  it('accepts an age in range and leaves an empty value to required', () => {
    expect(check(yearsAgo(30))).toBeNull();
    expect(check('')).toBeNull();
  });

  it('explains an age out of range, and rejects future and implausible dates', () => {
    expect(check(yearsAgo(10))).toEqual({age: 'Adults are 18 to 64.'});
    expect(check(yearsAgo(70))).toEqual({age: 'Adults are 18 to 64.'});
    expect(check(`${new Date().getFullYear() + 1}-01-01`)).toEqual({futureDate: true});
    expect(check('1850-01-01')).toEqual({date: true});
  });
});
