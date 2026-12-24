import { always, eventually, now } from "@antithesishq/bombadil";
import { extract } from "@antithesishq/bombadil/browser";
import { a11yStats } from "./a11y-stats.ts";

const phpFatalOrWarningPattern =
  /\b(?:Fatal error|Parse error|Uncaught (?:Error|Exception)|Application error|PDOException)\b|SQLSTATE\[|Zend_Db_Statement_Exception|Solarium\\Exception|\bTypeError:|(?:Warning|Notice):[^\n]{0,200}\.php\b|Stack trace:\s*\n\s*#0/;

const phpFatalOrWarningSnippet = extract((state) => {
  const text = state.document.body?.innerText ?? "";
  const match = text.match(phpFatalOrWarningPattern);
  return match ? match[0].slice(0, 240) : null;
});

const phpDeprecationSnippet = extract((state) => {
  const text = state.document.body?.innerText ?? "";
  const match = text.match(/Deprecated:[^\n]{0,200}\.php\b/);
  return match ? match[0].slice(0, 240) : null;
});

const pageTitle = extract((state) => ({
  ready: state.document.readyState === "complete",
  title: (state.document.title ?? "").trim(),
}));

const brokenImages = extract((state) => {
  const images = Array.from(state.document.querySelectorAll("img"));
  const broken: string[] = [];
  for (const img of images) {
    const src = img.getAttribute("src");
    if (!src || !img.complete || img.naturalWidth !== 0) {
      continue;
    }
    const rect = img.getBoundingClientRect();
    if (rect.width > 0 || rect.height > 0) {
      broken.push(src);
    }
  }
  return broken;
});

const staticAssetTypes = new Set(["script", "link", "img", "css"]);
const ajaxResourceTypes = new Set(["xmlhttprequest", "fetch"]);

/** Failed same-origin subresources of the page: server errors (5xx), or the other failures. */
function failedSubresources(win: Window, serverErrors: boolean): string[] {
  const originPrefix = `${win.location.origin}/`;
  const entries = win.performance.getEntriesByType("resource") as Array<{
    name?: string;
    initiatorType?: string;
    responseStatus?: number;
  }>;
  const issues = new Set<string>();
  for (const entry of entries) {
    const name = entry.name ?? "";
    const status = entry.responseStatus;
    if (!name.startsWith(originPrefix) || typeof status !== "number") {
      continue;
    }
    const pathname = name.slice(win.location.origin.length);
    const normalizedPath = pathname
      .replace(/^\/dev(?=\/|$)/, "")
      .toLowerCase();
    // Skip /stats endpoints because the external Episciences API is not provisioned locally/CI.
    if (normalizedPath === "/stats" || normalizedPath.startsWith("/stats/")) {
      continue;
    }
    const initiator = (entry.initiatorType ?? "").toLowerCase();
    const isFailed = serverErrors
      ? status >= 500
      : status === 404 ||
        (status >= 400 &&
          status < 500 &&
          (staticAssetTypes.has(initiator) ||
            ajaxResourceTypes.has(initiator)));
    if (isFailed) {
      issues.add(`${status} ${initiator} ${pathname}`);
    }
    if (issues.size >= 10) {
      break;
    }
  }
  return Array.from(issues);
}

const serverErrorSubresources = extract((state) =>
  failedSubresources(state.window, true),
);

const brokenSameOriginSubresources = extract((state) =>
  failedSubresources(state.window, false),
);

const duplicateForwardUrl = extract((state) => {
  const params = new URLSearchParams(state.window.location.search);
  const hasDuplicate =
    params.getAll("forward-controller").length > 1 ||
    params.getAll("forward-action").length > 1;
  return hasDuplicate ? state.window.location.href : null;
});

function isElementVisible(el: Element, win: Window): boolean {
  const rect = el.getBoundingClientRect();
  if (rect.width <= 0 || rect.height <= 0) {
    return false;
  }
  const style = win.getComputedStyle(el);
  return style.display !== "none" && style.visibility !== "hidden";
}

const hasVisibleLoader = extract((state) => {
  const loaders = state.document.querySelectorAll(
    ".dataTables_processing, .modal-body .spinner, .loading-spinner",
  );
  for (const el of Array.from(loaders)) {
    if (isElementVisible(el, state.window)) {
      return true;
    }
  }
  return false;
});

const hasOrphanBackdrop = extract((state) => {
  const backdrops = state.document.querySelectorAll(".modal-backdrop");
  let visibleBackdrop = false;
  for (const el of Array.from(backdrops)) {
    if (isElementVisible(el, state.window)) {
      visibleBackdrop = true;
      break;
    }
  }
  if (!visibleBackdrop) {
    return false;
  }
  const modals = state.document.querySelectorAll(
    ".modal.in, .modal.show, dialog[open]",
  );
  for (const el of Array.from(modals)) {
    if (isElementVisible(el, state.window)) {
      return false;
    }
  }
  return true;
});

const reflectedXssSignals = extract((state) => {
  const matches = state.document.querySelectorAll(
    'img[onerror], svg[onload], body[onload], iframe[src^="javascript:"], a[href^="javascript:alert"]',
  );
  const issues: string[] = [];
  const seen = new Set<string>();
  for (const el of Array.from(matches)) {
    const label = `${el.tagName.toLowerCase()}:${(el.outerHTML || "").slice(0, 100)}`;
    if (!seen.has(label)) {
      seen.add(label);
      issues.push(label);
      if (issues.length >= 5) {
        break;
      }
    }
  }
  return issues;
});

const injectedProbeElements = extract((state) => {
  const matches = state.document.querySelectorAll("[data-bombadil-probe]");
  const issues: string[] = [];
  const seen = new Set<string>();
  for (const el of Array.from(matches)) {
    const label = (el.outerHTML || el.tagName).slice(0, 120);
    if (!seen.has(label)) {
      seen.add(label);
      issues.push(label);
      if (issues.length >= 5) {
        break;
      }
    }
  }
  return issues;
});

const htmlLang = extract((state) => ({
  ready: state.document.readyState === "complete",
  lang: (state.document.documentElement?.getAttribute("lang") ?? "").trim(),
}));

// No PHP fatal/warning/notice or ZF1 application error should appear in DOM.
export const noPhpFatalOrWarningInDom = always(
  () => phpFatalOrWarningSnippet.current === null,
);

// Separate PHP deprecation notices from fatal errors for clean triage.
export const noPhpDeprecationInDom = always(
  () => phpDeprecationSnippet.current === null,
);

// Every fully loaded page should expose a non-empty HTML <title> (WCAG 2.4.2).
export const hasNonEmptyTitle = always(
  () => !pageTitle.current.ready || pageTitle.current.title.length > 0,
);

// The HTML <title> is plain text: browsers show its markup as is. The values typed by form-injection.ts are left out.
export const titleHasNoMarkup = always(
  () =>
    pageTitle.current.title.includes("data-bombadil-probe") ||
    !/<\/[a-z][a-z0-9]*>/i.test(pageTitle.current.title),
);

// Visible loaded images should have a non-zero intrinsic width.
export const noBrokenImages = always(() => brokenImages.current.length === 0);

// AJAX calls and other same-origin subresources must not answer with a server error (5xx).
// Apart from the missing files below, which would hide it in the reports.
export const noServerErrorOnXhr = always(
  () => serverErrorSubresources.current.length === 0,
);

// Same-origin subresources must not fail with 404 or asset 4xx statuses.
export const noBrokenSameOriginSubresources = always(
  () => brokenSameOriginSubresources.current.length === 0,
);

// Login forward parameters must not be duplicated when navigating across pages.
export const noDuplicateForwardParams = always(
  () => duplicateForwardUrl.current === null,
);

// Observational WCAG 2.1 AA metrics recorded in snapshots without failing states.
export const collectA11yMetrics = always(() => a11yStats.current !== null);

// DataTables and modal AJAX loaders should settle instead of spinning forever.
export const ajaxLoadersAlwaysSettle = always(
  now(() => hasVisibleLoader.current).implies(
    eventually(() => !hasVisibleLoader.current).within(5, "seconds"),
  ),
);

// Modal backdrops must not remain visible after all modals and dialogs close.
export const noOrphanModalBackdrop = always(
  now(() => hasOrphanBackdrop.current).implies(
    eventually(() => !hasOrphanBackdrop.current).within(3, "seconds"),
  ),
);

// Guard against reflected XSS payloads materialized as executable DOM nodes.
export const noReflectedXssSignals = always(
  () => reflectedXssSignals.current.length === 0,
);

// Guard against inert HTML probe markers injected via forms or search queries.
export const noInjectedProbeRendered = always(
  () => injectedProbeElements.current.length === 0,
);

// Always-on WCAG checks with zero noise on well-formed templates.
export const noMissingAltImages = always(
  () => a11yStats.current.missingAltImages === 0,
);

export const noInvalidFieldsWithoutDescribedBy = always(
  () => a11yStats.current.invalidFieldsWithoutDescribedBy === 0,
);

// Every loaded page should declare a non-empty lang attribute on <html> (WCAG 3.1.1).
export const htmlHasLangAttribute = always(
  () => !htmlLang.current.ready || htmlLang.current.lang.length > 0,
);
