import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";
import { ADMIN_DEEP_PATHS } from "../helpers/deep-navigation.ts";
import {
  createAclAwareHttpProperty,
  createRestrictedAccessProperty,
} from "../helpers/role-isolation.ts";

export * from "../helpers/authenticated-base.ts";

// Epiadmin-only routes forbidden to journal administrators/chief editors (acl.ini).
const restrictedPrefixes = [
  "/doi/settings",
  "/administratemailinglist/",
  "/import/",
];

const aclProbePaths = [
  "/doi/settings",
  "/administratemailinglist/index",
  "/import/index",
];

// A journal admin/chief editor must not access epiadmin-only administration pages.
export const noEpiadminPageAccess =
  createRestrictedAccessProperty(restrictedPrefixes);

// Allow 403/404/405 only on actively probed epiadmin-only paths.
export const noUnexpectedHttpErrorCodes =
  createAclAwareHttpProperty(restrictedPrefixes);

export const adminActions = buildAuthenticatedActions({
  deepPaths: ADMIN_DEEP_PATHS,
  aclProbePaths,
});
