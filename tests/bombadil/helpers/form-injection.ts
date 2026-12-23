import { actions, extract } from "@antithesishq/bombadil/browser";
import { injectFormValues } from "./custom-actions.ts";

const payloadKinds = [
  "xss_probe",
  "sql_syntax",
  "boundary",
  "unicode",
  "empty",
] as const;

const editableSelector =
  'input[type="text"], input[type="search"], input[type="email"], input[type="url"], input[type="number"], input[type="tel"], input:not([type]), textarea';

const hasEditableInputs = extract((state) => {
  if (state.document.readyState !== "complete") {
    return false;
  }
  const fields = Array.from(state.document.querySelectorAll(editableSelector));
  for (const el of fields) {
    if (
      (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement) &&
      !el.disabled &&
      !el.readOnly &&
      !/csrf|token|hash|password/i.test(el.name || "")
    ) {
      const rect = el.getBoundingClientRect();
      if (rect.width > 0 || rect.height > 0) {
        return true;
      }
    }
  }
  return false;
});

/** Safe form value injection: fills editable fields and submits only GET forms. */
export const safeFormInjectionActions = actions(() => {
  if (!hasEditableInputs.current) {
    return [];
  }
  return payloadKinds.map((kind) => injectFormValues(kind, false));
});

/** Mutating form value injection (PROFILE=forms): also submits non-destructive POST forms. */
export const mutatingFormInjectionActions = actions(() => {
  if (!hasEditableInputs.current) {
    return [];
  }
  return payloadKinds.map((kind) => injectFormValues(kind, true));
});
