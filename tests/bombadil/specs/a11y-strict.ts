import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";

export * from "../helpers/authenticated-base.ts";
export * from "../helpers/a11y-strict.ts";
export { noHttpErrorCodes } from "@antithesishq/bombadil/browser/defaults/properties";

export const a11yStrictActions = buildAuthenticatedActions({
  deepPaths: ["/user/dashboard", "/search/index"],
});
