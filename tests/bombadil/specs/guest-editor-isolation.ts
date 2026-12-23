import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";
import { GUEST_EDITOR_DEEP_PATHS } from "../helpers/deep-navigation.ts";
import {
  createAclAwareHttpProperty,
  createRestrictedAccessProperty,
} from "../helpers/role-isolation.ts";

export * from "../helpers/authenticated-base.ts";

// Journal-wide administrative routes forbidden to guest editors (acl.ini).
const restrictedPrefixes = [
  "/review/settings",
  "/volume/list",
  "/volume/add",
  "/section/list",
  "/section/add",
  "/grid/list",
  "/grid/add",
  "/administratemail/templates",
  "/administratemailinglist/",
  "/doi/settings",
  "/user/list",
];

const aclProbePaths = [
  "/review/settings",
  "/volume/list",
  "/volume/add",
  "/section/list",
  "/section/add",
  "/grid/list",
  "/grid/add",
  "/administratemail/templates",
  "/administratemailinglist/index",
  "/doi/settings",
  "/user/list",
];

// A guest editor must not access journal-wide configuration or admin pages.
export const noJournalAdminPageAccess =
  createRestrictedAccessProperty(restrictedPrefixes);

// Allow 403/404/405 only on actively probed restricted paths.
export const noUnexpectedHttpErrorCodes =
  createAclAwareHttpProperty(restrictedPrefixes);

export const guestEditorActions = buildAuthenticatedActions({
  deepPaths: GUEST_EDITOR_DEEP_PATHS,
  aclProbePaths,
});
