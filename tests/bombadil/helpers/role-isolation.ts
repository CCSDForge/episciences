import { always } from "@antithesishq/bombadil";
import { actions, extract } from "@antithesishq/bombadil/browser";
import { navigateTo } from "./custom-actions.ts";

const refusalPattern =
  /\b(403|access denied|accès refusé|not allowed|unauthorized|permission)\b/i;

function normalizePathname(pathname: string): string {
  return pathname.replace(/^\/dev(?=\/|$)/, "").toLowerCase();
}

export function createRestrictedAccessProperty(
  restrictedPaths: readonly string[],
) {
  const restrictedRouteViolation = extract((state) => {
    const path = normalizePathname(state.window.location.pathname);
    const isRestricted = restrictedPaths.some((prefix) =>
      path.startsWith(prefix),
    );
    if (!isRestricted) {
      return null;
    }
    const text = state.document.body?.innerText ?? "";
    if (refusalPattern.test(text)) {
      return null;
    }
    return state.window.location.href;
  });

  return always(() => restrictedRouteViolation.current === null);
}

/**
 * ACL-aware HTTP status property: allows 403/404/405 only when navigating to
 * an actively probed restricted path. Any 5xx or unexpected 4xx fails.
 */
export function createAclAwareHttpProperty(
  restrictedPaths: readonly string[],
) {
  const aclHttpViolation = extract((state) => {
    const first = state.window.performance.getEntriesByType("navigation")[0];
    const status =
      first && first instanceof PerformanceNavigationTiming
        ? first.responseStatus
        : null;
    if (status === null || status < 400) {
      return null;
    }
    const path = normalizePathname(state.window.location.pathname);
    const isRestricted = restrictedPaths.some((prefix) =>
      path.startsWith(prefix.toLowerCase()),
    );
    if (isRestricted && (status === 403 || status === 404 || status === 405)) {
      return null;
    }
    return `${status} ${state.window.location.href}`;
  });

  return always(() => aclHttpViolation.current === null);
}

/** Actively probe restricted ACL routes to verify server-side authorization. */
export function createActiveAclProbeActions(probePaths: readonly string[]) {
  const currentPath = extract((state) =>
    normalizePathname(state.window.location.pathname),
  );
  return actions(() => {
    const current = currentPath.current;
    return probePaths
      .filter((p) => p.toLowerCase() !== current)
      .map((p) => navigateTo(p));
  });
}

export function createHiddenUsernamesProperty(
  hiddenUsernames: readonly string[],
) {
  const lowerNames = hiddenUsernames.map((name) => name.toLowerCase());
  const hiddenUsernameLeak = extract((state) => {
    const path = normalizePathname(state.window.location.pathname);
    if (!path.startsWith("/paper/")) {
      return null;
    }
    const text = (state.document.body?.innerText ?? "").toLowerCase();
    for (const name of lowerNames) {
      if (text.includes(name)) {
        return name;
      }
    }
    return null;
  });

  return always(() => hiddenUsernameLeak.current === null);
}
