import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";

export * from "../helpers/authenticated-base.ts";
export { noHttpErrorCodes } from "@antithesishq/bombadil/browser/defaults/properties";

// Shared routes accessible to every authenticated role so PROFILE=forms can
// safely exercise POST form value injection without triggering admin 403s.
const sharedFormPaths = [
  "/user/dashboard",
  "/user/edit",
  "/search/index",
];

export const mutatingFormsActions = buildAuthenticatedActions({
  deepPaths: sharedFormPaths,
  mutateForms: true,
});
