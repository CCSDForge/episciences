import { registerCustomAction } from "@antithesishq/bombadil/browser";

// IMPORTANT: registerCustomAction handlers are serialized and executed inside
// Chromium, so they must not close over outer variables or helper functions.

/** Navigate to an internal path while preserving the manager /dev prefix. */
export const navigateTo = registerCustomAction(
  "navigateTo",
  async (_document: Document, window: Window, path: string): Promise<void> => {
    const currentPath = window.location.pathname;
    const isManager =
      currentPath === "/dev" || currentPath.startsWith("/dev/");
    const normalized = path.startsWith("/") ? path : `/${path}`;
    const target =
      isManager && !normalized.startsWith("/dev/") && normalized !== "/dev"
        ? `/dev${normalized}`
        : normalized;
    window.location.assign(target);
  },
);

/** Expand a closed Bootstrap dropdown menu so its links become clickable. */
export const openDropdownMenu = registerCustomAction(
  "openDropdownMenu",
  async (document: Document, window: Window): Promise<void> => {
    const toggles = Array.from(
      document.querySelectorAll("a.dropdown-toggle, button.dropdown-toggle"),
    );
    const closed = toggles.filter((el) => {
      const rect = el.getBoundingClientRect();
      if (rect.width <= 0 || rect.height <= 0) {
        return false;
      }
      const style = window.getComputedStyle(el);
      if (style.display === "none" || style.visibility === "hidden") {
        return false;
      }
      const container = el.closest(".dropdown, li");
      return !(container && container.classList.contains("open"));
    });
    if (closed.length === 0) {
      return;
    }
    const chosen = closed[Math.floor(Math.random() * closed.length)];
    (chosen as HTMLElement).click();
  },
);

/**
 * Inject benign QA boundary, encoding, syntax, or probe values into visible
 * editable inputs or forms. Never touches dangerous forms (logout, delete,
 * send, invite, publish, refuse, accept, password changes, impersonation).
 * Submits GET forms immediately; submits POST forms only when allowPostSubmit
 * is true (used by PROFILE=forms).
 */
export const injectFormValues = registerCustomAction(
  "injectFormValues",
  async (
    document: Document,
    window: Window,
    payloadKind: string,
    allowPostSubmit: boolean,
  ): Promise<void> => {
    const dangerousPattern =
      /user\/(?:login|logout|changepassword|delete|su)|logout|delete|remove|abandon|refuse|reject|publish|accept|revoke|archive|impersonate|send|invite|supprimer|retirer|refuser|publier|accepter|envoyer|inviter|deconnexion|déconnexion/i;
    const skipFieldNamePattern = /csrf|token|hash|password/i;

    const payloads: Record<
      string,
      { text: string; url: string; email: string; number: string }
    > = {
      xss_probe: {
        text: '"><span data-bombadil-probe="attr">x</span>',
        url: 'https://example.invalid/?q=<b data-bombadil-probe="url">x</b>',
        email: "probe@example.invalid",
        number: "42",
      },
      sql_syntax: {
        text: "test' OR '1'='1\" -- %_[]{}():*?~^!",
        url: "https://example.invalid/?q=a'b",
        email: "a'b@example.invalid",
        number: "-1",
      },
      boundary: {
        text: "A".repeat(300),
        url: "ftp://example.invalid/test",
        email: "not-an-email",
        number: "999999999",
      },
      unicode: {
        text: "Episciences - eaiou тест العربية 🔬",
        url: "https://example.invalid/test-accent",
        email: "user+tag@example.invalid",
        number: "0",
      },
      empty: {
        text: "   ",
        url: "   ",
        email: "   ",
        number: "",
      },
    };

    const chosenPayload = payloads[payloadKind] ?? payloads.unicode;

    const isVisible = (el: Element): boolean => {
      const rect = el.getBoundingClientRect();
      if (rect.width <= 0 || rect.height <= 0) {
        return false;
      }
      const style = window.getComputedStyle(el);
      return style.display !== "none" && style.visibility !== "hidden";
    };

    const setFieldValue = (
      el: HTMLInputElement | HTMLTextAreaElement,
      emitKeyup: boolean,
    ): void => {
      const type =
        el.tagName.toLowerCase() === "textarea"
          ? "textarea"
          : (el.getAttribute("type") ?? "text").toLowerCase();
      if (type === "url") {
        el.value = chosenPayload.url;
      } else if (type === "email") {
        el.value = chosenPayload.email;
      } else if (type === "number") {
        el.value = chosenPayload.number;
      } else {
        el.value = chosenPayload.text;
      }
      el.dispatchEvent(new Event("input", { bubbles: true }));
      el.dispatchEvent(new Event("change", { bubbles: true }));
      if (emitKeyup) {
        el.dispatchEvent(new Event("keyup", { bubbles: true }));
      }
      el.dispatchEvent(new Event("blur", { bubbles: true }));
    };

    const standaloneSearches = Array.from(
      document.querySelectorAll(
        '.dataTables_filter input[type="search"], input[type="search"]:not(form input)',
      ),
    ).filter((el): el is HTMLInputElement => {
      if (!(el instanceof HTMLInputElement)) {
        return false;
      }
      if (el.disabled || el.readOnly || !isVisible(el)) {
        return false;
      }
      return !skipFieldNamePattern.test(el.name || "");
    });

    const editableSelector =
      'input[type="text"], input[type="search"], input[type="email"], input[type="url"], input[type="number"], input[type="tel"], input:not([type]), textarea';

    const candidateForms = Array.from(document.querySelectorAll("form")).filter(
      (form) => {
        if (!isVisible(form)) {
          return false;
        }
        const action = form.getAttribute("action") ?? "";
        const id = form.id ?? "";
        if (dangerousPattern.test(action) || dangerousPattern.test(id)) {
          return false;
        }
        const submitButtons = Array.from(
          form.querySelectorAll(
            'button[type="submit"], button:not([type]), input[type="submit"]',
          ),
        );
        for (const btn of submitButtons) {
          const btnLabel = [
            btn.textContent ?? "",
            btn.getAttribute("value") ?? "",
            btn.getAttribute("aria-label") ?? "",
            btn.id ?? "",
          ].join(" ");
          if (dangerousPattern.test(btnLabel)) {
            return false;
          }
        }
        const fields = Array.from(form.querySelectorAll(editableSelector)).filter(
          (f): f is HTMLInputElement | HTMLTextAreaElement =>
            (f instanceof HTMLInputElement ||
              f instanceof HTMLTextAreaElement) &&
            !f.disabled &&
            !f.readOnly &&
            isVisible(f) &&
            !skipFieldNamePattern.test(f.name || ""),
        );
        return fields.length > 0;
      },
    );

    if (standaloneSearches.length > 0 && candidateForms.length === 0) {
      const target =
        standaloneSearches[
          Math.floor(Math.random() * standaloneSearches.length)
        ];
      setFieldValue(target, true);
      return;
    }

    if (standaloneSearches.length > 0 && Math.random() < 0.35) {
      const target =
        standaloneSearches[
          Math.floor(Math.random() * standaloneSearches.length)
        ];
      setFieldValue(target, true);
      return;
    }

    if (candidateForms.length === 0) {
      return;
    }

    const form =
      candidateForms[Math.floor(Math.random() * candidateForms.length)];
    const fields = Array.from(form.querySelectorAll(editableSelector)).filter(
      (f): f is HTMLInputElement | HTMLTextAreaElement =>
        (f instanceof HTMLInputElement || f instanceof HTMLTextAreaElement) &&
        !f.disabled &&
        !f.readOnly &&
        isVisible(f) &&
        !skipFieldNamePattern.test(f.name || ""),
    );

    for (const field of fields) {
      setFieldValue(field, false);
    }

    const selects = Array.from(form.querySelectorAll("select")).filter(
      (s): s is HTMLSelectElement =>
        s instanceof HTMLSelectElement &&
        !s.disabled &&
        isVisible(s) &&
        !dangerousPattern.test(s.name || "") &&
        !skipFieldNamePattern.test(s.name || ""),
    );
    for (const select of selects) {
      if (select.value !== "") {
        continue;
      }
      const validOption = Array.from(select.options).find(
        (opt) => !opt.disabled && opt.value !== "",
      );
      if (validOption) {
        select.value = validOption.value;
        select.dispatchEvent(new Event("change", { bubbles: true }));
      }
    }

    const method = (form.getAttribute("method") ?? "get").toLowerCase();
    const shouldSubmit =
      method === "get" || (method === "post" && allowPostSubmit);
    if (shouldSubmit) {
      // Submit with the button, as a user does: many controllers only handle
      // the POST when the name of the button ("submit") is in the request.
      const submitter = Array.from(form.elements).find(
        (el): el is HTMLButtonElement | HTMLInputElement =>
          (el instanceof HTMLButtonElement || el instanceof HTMLInputElement) &&
          el.type === "submit" &&
          !el.disabled &&
          isVisible(el),
      );
      form.requestSubmit(submitter);
    }
  },
);
