export const SALARY_DISPLAY_MAX_LENGTH = 40;

export interface SalaryValidationResult {
  readonly normalized: string;
  readonly length: number;
  readonly maxLength: number;
  readonly valid: boolean;
  readonly excess: number;
  readonly message: string;
}

/**
 * Counts Unicode code points consistently with backend PHP mb_strlen(..., 'UTF-8').
 */
export function getSalaryDisplayLength(value: string | null | undefined): number {
  const normalized = (value ?? '').trim();
  return [...normalized].length;
}

export function validateSalaryDisplay(value: string | null | undefined): SalaryValidationResult {
  const normalized = (value ?? '').trim();
  const length = [...normalized].length;
  const excess = Math.max(0, length - SALARY_DISPLAY_MAX_LENGTH);
  const valid = excess === 0;
  const message = valid
    ? ''
    : `Mức lương hiển thị đã đạt ${length}/${SALARY_DISPLAY_MAX_LENGTH} ký tự (vượt ${excess} ký tự). Vui lòng tối ưu nội dung ngắn gọn để đảm bảo trình bày trên poster và website.`;

  return {
    normalized,
    length,
    maxLength: SALARY_DISPLAY_MAX_LENGTH,
    valid,
    excess,
    message,
  };
}
