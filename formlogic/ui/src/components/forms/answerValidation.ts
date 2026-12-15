import type { FormField } from '../../types/form';
import { isUnsafePattern } from '../../lib/patternGuard';

// Public submission and the design preview must agree, including when a user
// switches modes, restores a draft, or jumps ahead from the checklist.
export function answerError(field: FormField, answer: unknown, required: boolean): string | undefined {
  if (['section', 'statement', 'calculated', 'welcome_screen', 'thank_you', 'hidden'].includes(field.type)) return;

  const empty = answer == null
    || (Array.isArray(answer) && !answer.length)
    || (typeof answer === 'string' && (!answer.trim()
      || (field.type === 'signature' && answer.startsWith('typed:') && !answer.slice(6).trim())));
  if (empty) return required ? 'This field is required' : undefined;

  for (const rule of field.validation ?? []) {
    if (rule.type === 'minLength' && typeof answer === 'string' && answer.length < Number(rule.value)) {
      return rule.message || 'Minimum ' + rule.value + ' characters required';
    }
    if (rule.type === 'maxLength' && typeof answer === 'string' && answer.length > Number(rule.value)) {
      return rule.message || 'Maximum ' + rule.value + ' characters allowed';
    }
    if (rule.type === 'min' && typeof answer === 'number' && answer < Number(rule.value)) {
      return rule.message || 'Minimum value is ' + rule.value;
    }
    if (rule.type === 'max' && typeof answer === 'number' && answer > Number(rule.value)) {
      return rule.message || 'Maximum value is ' + rule.value;
    }
    if (rule.type === 'pattern' && typeof answer === 'string') {
      const pattern = String(rule.value);
      try {
        if (!isUnsafePattern(pattern) && !new RegExp(pattern).test(answer)) return rule.message || 'Invalid format';
      } catch {
        // A malformed pattern from the form definition cannot be applied.
      }
    }
  }

  if (typeof answer === 'string') {
    if (field.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(answer)) {
      return 'Please enter a valid email address';
    }
    if (field.type === 'url' && !/^https?:\/\/.+\..+/.test(answer)) {
      return 'Please enter a valid URL (starting with http:// or https://)';
    }
  }

  // Number fields also carry native constraints outside the validation rules.
  if (field.type === 'number' && typeof answer === 'number') {
    const constraint = (v: unknown) => v == null || v === '' || !Number.isFinite(Number(v)) ? undefined : Number(v);
    const min = constraint(field.properties?.min);
    const max = constraint(field.properties?.max);
    const step = constraint(field.properties?.step);
    if (min !== undefined && answer < min) return 'Minimum value is ' + min;
    if (max !== undefined && answer > max) return 'Maximum value is ' + max;
    if (step && step > 0) {
      const steps = (answer - (min ?? 0)) / step;
      if (Math.abs(steps - Math.round(steps)) > 1e-9) {
        return min ? 'Value must be ' + min + ' plus a multiple of ' + step : 'Value must be a multiple of ' + step;
      }
    }
  }
}

export function firstInvalidAnswer(fields: FormField[], answers: Record<string, unknown>, required: (field: FormField) => boolean) {
  for (const field of fields) {
    const message = answerError(field, answers[field.id], required(field));
    if (message) return { id: field.id, message };
  }
}

export function focusInvalidAnswer(id: string) {
  const field = document.getElementById('field-' + id);
  if (!field) return;
  const input = field.querySelector<HTMLElement>('input:not([type="hidden"]), textarea, select, [role="radio"][tabindex="0"], button, [tabindex="0"]');
  input?.focus({ preventScroll: true });
  field.scrollIntoView?.({ block: 'center' });
}
