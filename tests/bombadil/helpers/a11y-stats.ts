import { extract } from "@antithesishq/bombadil/browser";

export const a11yStats = extract((state) => {
  let unlabeledIconButtons = 0;
  for (const btn of Array.from(state.document.querySelectorAll("button"))) {
    const rect = btn.getBoundingClientRect();
    if (rect.width <= 0 && rect.height <= 0) {
      continue;
    }
    const hasText = (btn.innerText ?? "").trim().length > 0;
    const hasLabel =
      (btn.getAttribute("aria-label") ?? "").trim().length > 0 ||
      (btn.getAttribute("aria-labelledby") ?? "").trim().length > 0 ||
      (btn.getAttribute("title") ?? "").trim().length > 0;
    if (!hasText && !hasLabel) {
      unlabeledIconButtons++;
    }
  }

  let missingAltImages = 0;
  for (const img of Array.from(state.document.querySelectorAll("img"))) {
    const rect = img.getBoundingClientRect();
    if (rect.width <= 0 && rect.height <= 0) {
      continue;
    }
    if (
      img.getAttribute("alt") === null &&
      img.getAttribute("aria-hidden") !== "true"
    ) {
      missingAltImages++;
    }
  }

  let emptyLinks = 0;
  for (const link of Array.from(state.document.querySelectorAll("a[href]"))) {
    const rect = link.getBoundingClientRect();
    if (rect.width <= 0 && rect.height <= 0) {
      continue;
    }
    const hasText = (link.innerText ?? "").trim().length > 0;
    const hasLabel =
      (link.getAttribute("aria-label") ?? "").trim().length > 0 ||
      (link.getAttribute("aria-labelledby") ?? "").trim().length > 0 ||
      (link.getAttribute("title") ?? "").trim().length > 0;
    let hasAltImage = false;
    for (const img of Array.from(link.querySelectorAll("img[alt]"))) {
      if ((img.getAttribute("alt") ?? "").trim().length > 0) {
        hasAltImage = true;
        break;
      }
    }
    if (!hasText && !hasLabel && !hasAltImage) {
      emptyLinks++;
    }
  }

  const invalidSet = new Set<Element>();
  for (const el of Array.from(
    state.document.querySelectorAll(
      '[aria-invalid="true"], .has-error input, .has-error select, .has-error textarea',
    ),
  )) {
    const rect = el.getBoundingClientRect();
    if (rect.width > 0 || rect.height > 0) {
      invalidSet.add(el);
    }
  }
  let invalidFieldsWithoutDescribedBy = 0;
  for (const el of Array.from(invalidSet)) {
    if ((el.getAttribute("aria-describedby") ?? "").trim().length === 0) {
      invalidFieldsWithoutDescribedBy++;
    }
  }

  let hasVisibleH1 = false;
  for (const h1 of Array.from(state.document.querySelectorAll("h1"))) {
    const rect = h1.getBoundingClientRect();
    if (rect.width > 0 || rect.height > 0) {
      hasVisibleH1 = true;
      break;
    }
  }
  const missingMainHeading =
    state.document.readyState === "complete" && !hasVisibleH1 ? 1 : 0;

  return {
    unlabeledIconButtons,
    missingAltImages,
    emptyLinks,
    invalidFieldsWithoutDescribedBy,
    missingMainHeading,
  };
});
