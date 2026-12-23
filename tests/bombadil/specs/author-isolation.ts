import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";
import { AUTHOR_DEEP_PATHS } from "../helpers/deep-navigation.ts";
import {
  createAclAwareHttpProperty,
  createHiddenIdentitiesProperty,
  createRestrictedAccessProperty,
  E2E_REFEREE,
  E2E_REVIEWER,
} from "../helpers/role-isolation.ts";

export * from "../helpers/authenticated-base.ts";

const restrictedPrefixes = [
  "/administratepaper/",
  "/review/settings",
  "/volume/list",
  "/section/list",
  "/grid/list",
  "/administratemail/",
  "/administratemailinglist/",
  "/doi/settings",
];

const aclProbePaths = [
  "/administratepaper/list",
  "/review/settings",
  "/volume/list",
  "/section/list",
  "/grid/list",
  "/administratemail/templates",
  "/administratemailinglist/index",
  "/doi/settings",
];

// An author must not view restricted editorial or administration pages.
export const noAdminPageAccess =
  createRestrictedAccessProperty(restrictedPrefixes);

// Allow 403/404/405 only on actively probed restricted paths.
export const noUnexpectedHttpErrorCodes =
  createAclAwareHttpProperty(restrictedPrefixes);

// An author must not see the identity of anonymous reviewers on paper pages.
export const noReviewerIdentityLeak = createHiddenIdentitiesProperty([
  E2E_REVIEWER,
  E2E_REFEREE,
]);

export const authorActions = buildAuthenticatedActions({
  deepPaths: AUTHOR_DEEP_PATHS,
  aclProbePaths,
});
