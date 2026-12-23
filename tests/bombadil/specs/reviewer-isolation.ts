import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";
import { REVIEWER_DEEP_PATHS } from "../helpers/deep-navigation.ts";
import {
  createAclAwareHttpProperty,
  createHiddenUsernamesProperty,
  createRestrictedAccessProperty,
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

// A reviewer must not view restricted editorial or administration pages.
export const noAdminPageAccess =
  createRestrictedAccessProperty(restrictedPrefixes);

// Allow 403/404/405 only on actively probed restricted paths.
export const noUnexpectedHttpErrorCodes =
  createAclAwareHttpProperty(restrictedPrefixes);

// A reviewer must not see another anonymous reviewer's username on paper pages.
export const noOtherReviewerIdentityLeak = createHiddenUsernamesProperty([
  "e2e_referee",
]);

export const reviewerActions = buildAuthenticatedActions({
  deepPaths: REVIEWER_DEEP_PATHS,
  aclProbePaths,
});
