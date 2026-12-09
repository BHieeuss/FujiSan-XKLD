import {
  getSalaryDisplayLength,
  SALARY_DISPLAY_MAX_LENGTH,
  validateSalaryDisplay,
} from './salary-validation';

describe('salary-validation', () => {
  it('accepts concise Vietnamese salary strings up to 40 characters', () => {
    const sample = 'Lương cơ bản: 1.049 yên/giờ'; // 27 characters
    expect(getSalaryDisplayLength(sample)).toBe(27);

    const result = validateSalaryDisplay(sample);
    expect(result.valid).toBeTrue();
    expect(result.excess).toBe(0);
    expect(result.message).toBe('');

    const exactForty = 'A'.repeat(SALARY_DISPLAY_MAX_LENGTH);
    const exactResult = validateSalaryDisplay(exactForty);
    expect(exactResult.length).toBe(40);
    expect(exactResult.valid).toBeTrue();
  });

  it('flags strings exceeding 40 characters with optimization guidance', () => {
    const tooLong = 'Lương cơ bản: 192.000 yên/tháng (chưa tăng ca)'; // 46 characters
    const result = validateSalaryDisplay(tooLong);

    expect(result.length).toBe(46);
    expect(result.valid).toBeFalse();
    expect(result.excess).toBe(6);
    expect(result.message).toContain('46/40');
    expect(result.message).toContain('tối ưu nội dung');
  });

  it('ignores surrounding whitespace when calculating displayed length', () => {
    const padded = `   ${'L'.repeat(40)}   `;
    const result = validateSalaryDisplay(padded);

    expect(result.length).toBe(40);
    expect(result.valid).toBeTrue();
  });
});
