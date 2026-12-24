import { buildAuthenticatedActions } from "../helpers/authenticated-actions.ts";
import { EDITOR_DEEP_PATHS } from "../helpers/deep-navigation.ts";

export * from "../helpers/authenticated-base.ts";
export { noHttpErrorCodes } from "@antithesishq/bombadil/browser/defaults/properties";

export const editorActions = buildAuthenticatedActions({
  deepPaths: EDITOR_DEEP_PATHS,
});
