/** Classification of the HTTP answers of the subresources of a page, used by common.ts. */

const staticAssetTypes = new Set(["script", "link", "img", "css"]);
const ajaxResourceTypes = new Set(["xmlhttprequest", "fetch"]);

/**
 * @param {number} status HTTP status of the answer
 * @param {string} initiator initiator type of the resource, in lower case
 * @returns {"server-error" | "broken" | null} null when the answer is not reported
 */
function subresourceFailure(status, initiator) {
  if (status >= 500) {
    return "server-error";
  }
  const isReported4xx =
    status === 404 ||
    (status >= 400 &&
      (staticAssetTypes.has(initiator) || ajaxResourceTypes.has(initiator)));
  return isReported4xx ? "broken" : null;
}

module.exports = { subresourceFailure };
