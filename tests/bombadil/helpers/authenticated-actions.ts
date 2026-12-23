import { weighted } from "@antithesishq/bombadil/browser";
import { defaultActions } from "@antithesishq/bombadil/browser/defaults";
import { createDeepNavigationActions } from "./deep-navigation.ts";
import {
  mutatingFormInjectionActions,
  safeFormInjectionActions,
} from "./form-injection.ts";
import { createActiveAclProbeActions } from "./role-isolation.ts";

const blockedHrefSubstrings = [
  "/user/logout",
  "/user/changepassword",
  "/user/edit",
  "/user/delete",
  "/user/su",
  "logout",
  "delete",
  "remove",
  "abandon",
  "refuse",
  "reject",
  "publish",
  "accept",
  "revoke",
  "archive",
  "/pdf",
  "/xml",
  "/tei",
  "/bibtex",
  "/export",
  "/download",
  "/file/",
  "format=",
  // /stats queries the external Episciences API, which is not provisioned for
  // the dev journal in local/CI environments and returns HTTP 503.
  "/stats",
];

const readOnlyLabelPattern =
  /\b(search|rechercher|filter|filtrer|close|fermer|next|previous|details|view)\b/i;

const destructiveLabelPattern =
  /\b(logout|log out|sign out|déconnexion|deconnexion|delete|supprimer|remove|retirer|abandon|reject|refuse|refuser|publish|publier|accept|accepter|send|envoyer|invite|inviter|save|enregistrer|confirm|confirmer|revoke|archive|impersonate|switch user|change password|modifier le mot de passe)\b/i;

const mutateBlockedLabelPattern =
  /\b(logout|log out|sign out|déconnexion|deconnexion|delete|supprimer|remove|retirer|abandon|reject|refuse|refuser|publish|publier|accept|accepter|send|envoyer|invite|inviter|revoke|archive|impersonate|switch user|change password|modifier le mot de passe)\b/i;

function makeActionFilter(allowMutateButtons: boolean) {
  const labelPattern = allowMutateButtons
    ? mutateBlockedLabelPattern
    : destructiveLabelPattern;

  return (action: unknown): boolean => {
    if (!action || typeof action !== "object" || !("Click" in action)) {
      return true;
    }
    const click = (
      action as { Click?: { fingerprint?: Record<string, unknown> } }
    ).Click;
    const fp = click?.fingerprint;
    if (!fp) {
      return true;
    }

    const href = typeof fp.href === "string" ? fp.href.toLowerCase() : "";
    if (href && blockedHrefSubstrings.some((part) => href.includes(part))) {
      return false;
    }

    const tag = typeof fp.tag === "string" ? fp.tag.toLowerCase() : "";
    if (tag === "button" || tag === "input" || tag === "a") {
      const label = [fp.textContent, fp.accessibleName, fp.id, fp.nameAttr]
        .filter((v): v is string => typeof v === "string" && v.length > 0)
        .join(" ");
      if (
        label &&
        labelPattern.test(label) &&
        !readOnlyLabelPattern.test(label)
      ) {
        return false;
      }
    }

    return true;
  };
}

export interface AuthenticatedActionsOptions {
  deepPaths: readonly string[];
  aclProbePaths?: readonly string[];
  mutateForms?: boolean;
  includeSearchProbes?: boolean;
}

/** Build a single weighted action generator for an authenticated role spec. */
export function buildAuthenticatedActions(options: AuthenticatedActionsOptions) {
  const {
    deepPaths,
    aclProbePaths,
    mutateForms = false,
    includeSearchProbes = true,
  } = options;

  const baseActions = defaultActions.filter(makeActionFilter(mutateForms));
  const deepNav = createDeepNavigationActions(deepPaths, includeSearchProbes);
  const formActions = mutateForms
    ? mutatingFormInjectionActions
    : safeFormInjectionActions;

  const entries: [number, typeof baseActions][] = [
    [50, baseActions],
    [22, deepNav],
    [18, formActions],
  ];
  if (aclProbePaths && aclProbePaths.length > 0) {
    entries.push([10, createActiveAclProbeActions(aclProbePaths)]);
  }
  return weighted(entries);
}
