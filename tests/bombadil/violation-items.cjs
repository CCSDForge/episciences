/**
 * What a violation is about, read from the snapshots of its state: summarize.mjs lists each
 * distinct item, so that a failure present on every page does not hide the others.
 */

/** Snapshot (extract cell of the specs) holding the items of a property */
const snapshotOfProperty = new Map([
  ["noServerErrorSubresources", "serverErrorSubresources"],
  ["noBrokenSameOriginSubresources", "brokenSameOriginSubresources"],
  ["noBrokenImages", "brokenImages"],
  ["noPhpFatalOrWarningInDom", "phpFatalOrWarningSnippet"],
  ["noPhpDeprecationInDom", "phpDeprecationSnippet"],
  ["noReflectedXssSignals", "reflectedXssSignals"],
  ["noInjectedProbeRendered", "injectedProbeElements"],
  ["allAuthenticatedPostFormsHaveCsrf", "missingCsrfForms"],
  ["noDoubleManagerPrefix", "doublePrefixIssues"],
  ["allInternalLinksHaveManagerPrefix", "unprefixedInternalLinks"],
  ["allInternalFormsHaveManagerPrefix", "unprefixedInternalForms"],
  ["noLegacyJournalHostLinks", "legacyHostLinks"],
]);

const MAX_ITEM_LENGTH = 180;

/**
 * One line, safe inside a Markdown code span. The query string is left out: the same address
 * called with other parameters is the same item.
 */
function normalize(value) {
  const text = typeof value === "string" ? value : JSON.stringify(value);
  return text
    .replace(/(\/[^\s?"'<>]*)\?\S*/g, "$1")
    .replace(/\s+/g, " ")
    .replace(/`/g, "'")
    .trim()
    .slice(0, MAX_ITEM_LENGTH);
}

/**
 * @param {string} property name of the violated property
 * @param {Record<string, unknown>} snapshots snapshots of the state, by name
 * @returns {string[]} distinct items, empty for a property without items
 */
function violationItems(property, snapshots) {
  const value = snapshots[snapshotOfProperty.get(property)];
  if (value === null || value === undefined || value === "") {
    return [];
  }
  const values = Array.isArray(value) ? value : [value];
  return Array.from(new Set(values.map(normalize).filter(Boolean)));
}

module.exports = { violationItems };
