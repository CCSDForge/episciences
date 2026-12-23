import { actions, extract, weighted } from "@antithesishq/bombadil/browser";
import { navigateTo, openDropdownMenu } from "./custom-actions.ts";

const detailLinkPatterns = [
  "/administratepaper/view",
  "/paper/view",
  "/paper/rating",
  "/volume/edit",
  "/volume/view",
  "/section/edit",
  "/section/view",
  "/grid/view",
  // Not /administratemail/edittemplate: it only answers to the XHR POST of its
  // modal, a direct navigation gets a 403.
];

const searchProbes = [
  "/search/index?q=%27%20OR%201%3D1",
  "/search/index?q=%3Cb+data-bombadil-probe%3D%22q%22%3Ex%3C%2Fb%3E",
  "/search/index?q=%22%5B%5D%7B%7D%28%29%3A*%3F~%5E!",
];

const currentNormalizedPath = extract(
  (state) =>
    `${state.window.location.pathname.replace(/^\/dev(?=\/|$)/, "")}${state.window.location.search}`,
);

const deepDetailLinks = extract((state) => {
  const origin = state.window.location.origin;
  const results: string[] = [];
  const seen = new Set<string>();

  for (const link of Array.from(state.document.querySelectorAll("a[href]"))) {
    const rawHref = (link.getAttribute("href") ?? "").trim();
    if (!rawHref || rawHref.startsWith("#") || rawHref.startsWith("javascript:")) {
      continue;
    }
    let parsed: URL;
    try {
      parsed = new URL(rawHref, state.window.location.href);
    } catch {
      continue;
    }
    if (parsed.origin !== origin) {
      continue;
    }
    const normalizedPath = parsed.pathname.replace(/^\/dev(?=\/|$)/, "");
    const lower = normalizedPath.toLowerCase();
    if (!detailLinkPatterns.some((pattern) => lower.startsWith(pattern))) {
      continue;
    }
    const candidate = `${normalizedPath}${parsed.search}`;
    if (!seen.has(candidate)) {
      seen.add(candidate);
      results.push(candidate);
      if (results.length >= 12) {
        break;
      }
    }
  }

  return results;
});

/** Build a weighted action generator for deep navigation, detail views, and dropdowns. */
export function createDeepNavigationActions(
  staticPaths: readonly string[],
  includeSearchProbes = true,
) {
  const staticNav = actions(() => {
    const current = currentNormalizedPath.current;
    return staticPaths
      .filter((p) => p !== current)
      .map((p) => navigateTo(p));
  });

  const detailNav = actions(() => {
    const current = currentNormalizedPath.current;
    return deepDetailLinks.current
      .filter((p) => p !== current)
      .map((p) => navigateTo(p));
  });

  const dropdownNav = actions(() => [openDropdownMenu()]);

  const probeNav = actions(() => {
    const current = currentNormalizedPath.current;
    return searchProbes
      .filter((p) => p !== current)
      .map((p) => navigateTo(p));
  });

  const entries: [number, ReturnType<typeof actions>][] = [
    [4, staticNav],
    [5, detailNav],
    [3, dropdownNav],
  ];
  if (includeSearchProbes) {
    entries.push([2, probeNav]);
  }
  return weighted(entries);
}

// The other /browse/ pages (volumes, sections, special issues) only exist when
// the menu of the journal has them, and answer 404 otherwise: they are reached
// by following the links of the menu.
export const ANONYMOUS_DEEP_PATHS = [
  "/",
  "/browse/latest",
  "/browse/regularissues",
  "/search/index",
  "/accessibility",
  "/user/create",
  "/user/lostpassword",
  "/user/lostlogin",
];

export const AUTHOR_DEEP_PATHS = [
  "/user/dashboard",
  "/user/edit",
  "/paper/submitted",
  "/submit/index",
  "/browse/latest",
  "/search/index",
];

export const REVIEWER_DEEP_PATHS = [
  "/user/dashboard",
  "/user/edit",
  "/paper/ratings",
  "/paper/submitted",
  "/browse/latest",
  "/search/index",
];

export const GUEST_EDITOR_DEEP_PATHS = [
  "/user/dashboard",
  "/user/edit",
  "/administratepaper/assigned",
  "/paper/ratings",
  "/paper/submitted",
  "/browse/latest",
  "/search/index",
];

export const COPY_EDITOR_DEEP_PATHS = [
  "/user/dashboard",
  "/user/edit",
  "/administratepaper/assigned",
  "/administratepaper/assigned/ce/1",
  "/browse/latest",
  "/search/index",
];

export const EDITOR_DEEP_PATHS = [
  "/user/dashboard",
  "/administratepaper/list",
  "/administratepaper/assigned",
  "/paper/ratings",
  "/paper/submitted",
  "/administratemail/templates",
  "/browse/latest",
  "/search/index",
];

export const SECRETARY_DEEP_PATHS = [
  "/user/dashboard",
  "/administratepaper/list",
  "/administratepaper/assigned",
  "/volume/list",
  "/volume/add",
  "/section/list",
  "/section/add",
  "/grid/list",
  "/grid/add",
  "/administratemail/templates",
  "/administratemail/reminders",
  "/administratemail/send",
  "/search/index",
];

// For e2e_admin (administrator + chief_editor, not epiadmin).
// Excludes /stats, /doi/settings, /administratemailinglist/, and /import/.
export const ADMIN_DEEP_PATHS = [
  "/administratepaper/list",
  "/administratepaper/assigned",
  "/review/settings",
  "/volume/list",
  "/volume/add",
  "/section/list",
  "/section/add",
  "/grid/list",
  "/grid/add",
  "/administratemail/templates",
  "/administratemail/history",
  "/administratemail/reminders",
  "/administratemail/send",
  "/website/common",
  "/website/style",
  "/website/header",
  "/website/menu",
  "/website/news",
  "/website/public",
  "/user/list",
  "/user/dashboard",
  "/search/index",
];
