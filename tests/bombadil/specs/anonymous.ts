import { weighted } from "@antithesishq/bombadil/browser";
import { defaultActions } from "@antithesishq/bombadil/browser/defaults";
import {
  ANONYMOUS_DEEP_PATHS,
  createDeepNavigationActions,
} from "../helpers/deep-navigation.ts";
import { safeFormInjectionActions } from "../helpers/form-injection.ts";
import { submitsPostForm } from "../helpers/post-submit-guard.ts";
import {
  createAclAwareHttpProperty,
  createActiveAclProbeActions,
  createRestrictedAccessProperty,
} from "../helpers/role-isolation.ts";

export {
  noUncaughtExceptions,
  noUnhandledPromiseRejections,
  noConsoleErrors,
} from "@antithesishq/bombadil/browser/defaults/properties";

export * from "../helpers/common.ts";

const anonymousRestrictedPrefixes = [
  "/administratepaper/",
  "/review/settings",
  "/user/list",
  "/administratemail/",
];

const anonymousAclProbePaths = [
  "/administratepaper/list",
  "/review/settings",
  "/user/list",
  "/administratemail/templates",
];

// Anonymous visitors must not view authenticated editorial or admin pages.
export const noAnonymousAdminAccess = createRestrictedAccessProperty(
  anonymousRestrictedPrefixes,
  { loginFormIsRefusal: true },
);

// Allow 403/404/405 only on actively probed restricted paths; fail on 5xx or unexpected 4xx.
export const noUnexpectedHttpErrorCodes = createAclAwareHttpProperty(
  anonymousRestrictedPrefixes,
);

export const anonymousActions = weighted([
  [50, defaultActions.filter((action: unknown) => !submitsPostForm(action))],
  [22, createDeepNavigationActions(ANONYMOUS_DEEP_PATHS, true)],
  [18, safeFormInjectionActions],
  [10, createActiveAclProbeActions(anonymousAclProbePaths)],
]);
