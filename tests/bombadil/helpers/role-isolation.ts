import { always } from "@antithesishq/bombadil";
import { actions, extract } from "@antithesishq/bombadil/browser";
import { navigateTo } from "./custom-actions.ts";

const refusalStatuses = new Set([403, 404, 405]);

export interface RestrictedAccessOptions {
  /**
   * Accept the login form as a refusal: an anonymous visitor gets it at the
   * requested URL with HTTP 200. Leave it off for authenticated roles, where a
   * login form means that the session was lost.
   */
  loginFormIsRefusal?: boolean;
}

function normalizePathname(pathname: string): string {
  return pathname.replace(/^\/dev(?=\/|$)/, "").toLowerCase();
}

/**
 * Restricted routes must be refused. The refusal is read from the HTTP status,
 * never from the page text, which may contain "403" or "permission" by chance.
 */
export function createRestrictedAccessProperty(
  restrictedPaths: readonly string[],
  { loginFormIsRefusal = false }: RestrictedAccessOptions = {},
) {
  const restrictedRouteViolation = extract((state) => {
    const path = normalizePathname(state.window.location.pathname);
    const isRestricted = restrictedPaths.some((prefix) =>
      path.startsWith(prefix),
    );
    if (!isRestricted) {
      return null;
    }
    const navigation =
      state.window.performance.getEntriesByType("navigation")[0];
    if (
      navigation instanceof PerformanceNavigationTiming &&
      refusalStatuses.has(navigation.responseStatus)
    ) {
      return null;
    }
    // The page may still be loading: the login form is only known to be absent
    // once the document is parsed.
    if (
      loginFormIsRefusal &&
      (state.document.readyState === "loading" ||
        state.document.querySelector("form#loginform") !== null)
    ) {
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
    if (isRestricted && refusalStatuses.has(status)) {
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

/** Every form under which the identity of an E2E account can be displayed. */
export interface HiddenIdentity {
  /** Also covers the email address, which starts with the username */
  username: string;
  /** Screen name, as displayed on the paper pages */
  screenName: string;
}

// Accounts created by scripts/E2ESeedCommand.php
export const E2E_REVIEWER: HiddenIdentity = {
  username: "e2e_reviewer",
  screenName: "E2E Reviewer",
};

export const E2E_REFEREE: HiddenIdentity = {
  username: "e2e_referee",
  screenName: "E2E Referee",
};

export function createHiddenIdentitiesProperty(
  hiddenIdentities: readonly HiddenIdentity[],
) {
  const lowerNames = hiddenIdentities.flatMap(({ username, screenName }) => [
    username.toLowerCase(),
    screenName.toLowerCase(),
  ]);
  const hiddenUsernameLeak = extract((state) => {
    const path = normalizePathname(state.window.location.pathname);
    if (!path.startsWith("/paper/")) {
      return null;
    }
    const text = (state.document.body?.innerText ?? "")
      .replace(/\s+/g, " ")
      .toLowerCase();
    for (const name of lowerNames) {
      if (text.includes(name)) {
        return name;
      }
    }
    return null;
  });

  return always(() => hiddenUsernameLeak.current === null);
}
