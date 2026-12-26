import { always } from "@antithesishq/bombadil";
import { extract } from "@antithesishq/bombadil/browser";

// Re-export default browser properties explicitly so our restricted action
// generator is not bypassed by a wildcard re-export of defaultActions.
// noHttpErrorCodes is intentionally omitted so each spec can export either
// noHttpErrorCodes or an ACL-aware HTTP status property.
export {
  noUncaughtExceptions,
  noUnhandledPromiseRejections,
  noConsoleErrors,
} from "@antithesishq/bombadil/browser/defaults/properties";

export * from "./common.ts";

const missingCsrfForms = extract((state) => {
  if (state.document.readyState !== "complete") {
    return [];
  }
  const issues: string[] = [];
  const seen = new Set<string>();
  const pathname = state.window.location.pathname;

  for (const form of Array.from(state.document.querySelectorAll("form"))) {
    const method = (form.getAttribute("method") ?? "get").toLowerCase();
    if (method !== "post") {
      continue;
    }
    const rect = form.getBoundingClientRect();
    if (rect.width <= 0 && rect.height <= 0) {
      continue;
    }
    const action = (form.getAttribute("action") ?? "").trim();
    const actionLower = action.toLowerCase();
    // Skip login/logout forms and the read-only reviewer invitation navigation
    // POST form (actual submission goes to /administratepaper/savereviewerinvitation,
    // which enforces Episciences_Csrf_Helper).
    if (
      actionLower.includes("/user/login") ||
      actionLower.includes("/user/logout") ||
      actionLower.includes("/administratepaper/invitereviewer")
    ) {
      continue;
    }
    // Skip the button switching an editorial page to edit mode (page/render.phtml):
    // it displays the edit form and changes nothing.
    if (
      action === "#" &&
      form.querySelector('input[type="hidden"][name="method"][value="edit"]')
    ) {
      continue;
    }
    // Skip the ORCID form of the paper pages: updateOrcidAuthors.js submits it with
    // XHR and the session token, which postorcidauthorAction() validates.
    if (form.id === "post-orcid-author") {
      continue;
    }
    // Skip the editor assignment forms of the lists of volumes and sections:
    // volume-assignment.js and section-assignment.js send them with ajaxRequest() and
    // the session token, which both saveeditorsAction() validate.
    if (/\/(?:volume|section)\/saveeditors$/.test(actionLower)) {
      continue;
    }
    const hasSubmitControl =
      form.querySelector(
        'button[type="submit"], button:not([type]), input[type="submit"], input[type="image"]',
      ) !== null;
    if (!hasSubmitControl) {
      continue;
    }

    let hasCsrfField = false;
    for (const input of Array.from(
      form.querySelectorAll('input[type="hidden"]'),
    )) {
      const name = input.getAttribute("name") ?? "";
      const value = (input.getAttribute("value") ?? "").trim();
      // An empty field protects nothing
      if (
        (value !== "" && /csrf|token|hash/i.test(name)) ||
        /^[a-f0-9]{32,}$/i.test(value)
      ) {
        hasCsrfField = true;
        break;
      }
    }

    if (!hasCsrfField) {
      const label = `${form.id ? `#${form.id}:` : ""}${action || pathname}`;
      if (!seen.has(label) && issues.length < 10) {
        seen.add(label);
        issues.push(label);
      }
    }
  }

  return issues;
});

const currentPathname = extract((state) =>
  state.window.location.pathname.replace(/^\/dev(?=\/|$)/, ""),
);

// Cookie injection and logout filtering should keep the session authenticated.
export const staysAuthenticated = always(
  () => currentPathname.current !== "/user/login",
);

// Authenticated POST forms should carry a CSRF token or Zend hash hidden field.
export const allAuthenticatedPostFormsHaveCsrf = always(
  () => missingCsrfForms.current.length === 0,
);
