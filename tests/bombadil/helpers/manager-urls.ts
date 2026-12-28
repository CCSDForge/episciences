import { always } from "@antithesishq/bombadil";
import { extract } from "@antithesishq/bombadil/browser";

const managerPrefix = "/dev";

// Mirrors application/modules/journal/controllers/*Controller.php.
const journalControllers = new Set([
  "accessibility",
  "activity",
  "administrate",
  "administrategraphabstract",
  "administratelinkeddata",
  "administratemail",
  "administratemailinglist",
  "administratepaper",
  "browse",
  "coi",
  "comments",
  "doi",
  "error",
  "export",
  "feed",
  "file",
  "folder",
  "grid",
  "index",
  "news",
  "page",
  "paper",
  "partial",
  "review",
  "reviewer",
  "rights",
  "robots",
  "rss",
  "search",
  "section",
  "sitemap",
  "stats",
  "submissionchecklist",
  "submit",
  "user",
  "volume",
  "website",
]);

function isWithinManagerPrefix(pathname: string): boolean {
  return pathname === managerPrefix || pathname.startsWith(`${managerPrefix}/`);
}

function isUnprefixedInternalPath(pathname: string): boolean {
  if (isWithinManagerPrefix(pathname)) {
    return false;
  }
  const firstSegment =
    pathname.replace(/^\/+/, "").split("/")[0]?.toLowerCase() ?? "";
  // An empty segment is "/", the root of the manager host and not the journal home
  return (
    firstSegment === "" ||
    journalControllers.has(firstSegment) ||
    /^\d+$/.test(firstSegment)
  );
}

function hasDoublePrefix(pathname: string): boolean {
  const doublePrefix = `${managerPrefix}${managerPrefix}`;
  return pathname === doublePrefix || pathname.startsWith(`${doublePrefix}/`);
}

function resolveSameOriginPath(raw: string, baseHref: string, origin: string): string | null {
  const trimmed = raw.trim();
  if (
    !trimmed ||
    trimmed.startsWith("#") ||
    /^(?:javascript|mailto|tel|data|blob):/i.test(trimmed)
  ) {
    return null;
  }
  try {
    const parsed = new URL(trimmed, baseHref);
    if (parsed.origin !== origin) {
      return null;
    }
    return parsed.pathname;
  } catch {
    return null;
  }
}

const pathnameOutsidePrefix = extract((state) => {
  const pathname = state.window.location.pathname;
  return isWithinManagerPrefix(pathname) ? null : pathname;
});

const doublePrefixIssues = extract((state) => {
  const issues: string[] = [];
  const seen = new Set<string>();
  const record = (value: string) => {
    if (!seen.has(value) && issues.length < 10) {
      seen.add(value);
      issues.push(value);
    }
  };

  if (hasDoublePrefix(state.window.location.pathname)) {
    record(`location:${state.window.location.pathname}`);
  }

  if (state.document.readyState !== "complete") {
    return issues;
  }

  const baseHref = state.window.location.href;
  const origin = state.window.location.origin;

  for (const anchor of Array.from(state.document.querySelectorAll("a[href]"))) {
    const pathname = resolveSameOriginPath(
      anchor.getAttribute("href") ?? "",
      baseHref,
      origin,
    );
    if (pathname && hasDoublePrefix(pathname)) {
      record(`a:${pathname}`);
    }
  }

  for (const form of Array.from(
    state.document.querySelectorAll("form[action]"),
  )) {
    const pathname = resolveSameOriginPath(
      form.getAttribute("action") ?? "",
      baseHref,
      origin,
    );
    if (pathname && hasDoublePrefix(pathname)) {
      record(`form:${pathname}`);
    }
  }

  return issues;
});

const unprefixedInternalLinks = extract((state) => {
  if (state.document.readyState !== "complete") {
    return [];
  }
  const issues: string[] = [];
  const seen = new Set<string>();
  const baseHref = state.window.location.href;
  const origin = state.window.location.origin;

  for (const anchor of Array.from(state.document.querySelectorAll("a[href]"))) {
    const pathname = resolveSameOriginPath(
      anchor.getAttribute("href") ?? "",
      baseHref,
      origin,
    );
    if (
      pathname &&
      isUnprefixedInternalPath(pathname) &&
      !seen.has(pathname) &&
      issues.length < 10
    ) {
      seen.add(pathname);
      issues.push(pathname);
    }
  }

  return issues;
});

const unprefixedInternalForms = extract((state) => {
  if (state.document.readyState !== "complete") {
    return [];
  }
  const issues: string[] = [];
  const seen = new Set<string>();
  const baseHref = state.window.location.href;
  const origin = state.window.location.origin;

  for (const form of Array.from(
    state.document.querySelectorAll("form[action]"),
  )) {
    const action = (form.getAttribute("action") ?? "").trim();
    if (!action) {
      continue;
    }
    const pathname = resolveSameOriginPath(action, baseHref, origin);
    if (!pathname || !isUnprefixedInternalPath(pathname)) {
      continue;
    }
    const label = form.id ? `#${form.id}:${pathname}` : pathname;
    if (!seen.has(label) && issues.length < 10) {
      seen.add(label);
      issues.push(label);
    }
  }

  return issues;
});

// In manager mode (APP_MODE=manager), every navigated route must stay under /dev/.
export const staysInManagerPrefix = always(
  () => pathnameOutsidePrefix.current === null,
);

// Prevent double prefix regressions (/dev/dev/...) in location, links, and forms.
export const noDoubleManagerPrefix = always(
  () => doublePrefixIssues.current.length === 0,
);

// Audit every same-origin internal <a href> on the page for the /dev/ prefix.
export const allInternalLinksHaveManagerPrefix = always(
  () => unprefixedInternalLinks.current.length === 0,
);

const legacyHostLinks = extract((state) => {
  if (state.document.readyState !== "complete") {
    return [];
  }
  const currentHost = state.window.location.hostname.toLowerCase();
  if (!currentHost.startsWith("manager-")) {
    return [];
  }
  const legacyHost = currentHost.replace(/^manager-/, "");
  const baseHref = state.window.location.href;
  const issues: string[] = [];
  const seen = new Set<string>();

  const inspect = (raw: string, tagPrefix: string) => {
    const trimmed = raw.trim();
    if (
      !trimmed ||
      trimmed.startsWith("#") ||
      /^(?:javascript|mailto|tel|data|blob):/i.test(trimmed)
    ) {
      return;
    }
    try {
      const parsed = new URL(trimmed, baseHref);
      if (parsed.hostname.toLowerCase() !== legacyHost) {
        return;
      }
      const entry = `${tagPrefix}:${parsed.href.slice(0, 120)}`;
      if (!seen.has(entry) && issues.length < 10) {
        seen.add(entry);
        issues.push(entry);
      }
    } catch {
      // Ignore malformed URLs.
    }
  };

  for (const anchor of Array.from(state.document.querySelectorAll("a[href]"))) {
    inspect(anchor.getAttribute("href") ?? "", "a");
  }
  for (const form of Array.from(
    state.document.querySelectorAll("form[action]"),
  )) {
    inspect(form.getAttribute("action") ?? "", "form");
  }

  return issues;
});

// Audit every same-origin internal <form action> on the page for the /dev/ prefix.
export const allInternalFormsHaveManagerPrefix = always(
  () => unprefixedInternalForms.current.length === 0,
);

// In manager mode, links and forms must not leak back to the legacy journal host.
export const noLegacyJournalHostLinks = always(
  () => legacyHostLinks.current.length === 0,
);
