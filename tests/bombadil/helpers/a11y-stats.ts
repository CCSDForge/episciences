import { extract } from "@antithesishq/bombadil/browser";

/** The alternative text of an image names the button or the link around it. */
function hasImageWithAlt(el: Element): boolean {
  return Array.from(el.querySelectorAll("img[alt]")).some(
    (img) => (img.getAttribute("alt") ?? "").trim().length > 0,
  );
}

/** Kept for the mouse only: neither read by assistive technologies nor reached with the keyboard. */
function isForMouseOnly(el: Element): boolean {
  return (
    el.getAttribute("tabindex") === "-1" &&
    el.closest('[aria-hidden="true"]') !== null
  );
}

export const a11yStats = extract((state) => {
  let unlabeledIconButtons = 0;
  for (const btn of Array.from(state.document.querySelectorAll("button"))) {
    const rect = btn.getBoundingClientRect();
    if ((rect.width <= 0 && rect.height <= 0) || isForMouseOnly(btn)) {
      continue;
    }
    const hasText = (btn.innerText ?? "").trim().length > 0;
    const hasLabel =
      (btn.getAttribute("aria-label") ?? "").trim().length > 0 ||
      (btn.getAttribute("aria-labelledby") ?? "").trim().length > 0 ||
      (btn.getAttribute("title") ?? "").trim().length > 0;
    if (!hasText && !hasLabel && !hasImageWithAlt(btn)) {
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
    if ((rect.width <= 0 && rect.height <= 0) || isForMouseOnly(link)) {
      continue;
    }
    const hasText = (link.innerText ?? "").trim().length > 0;
    const hasLabel =
      (link.getAttribute("aria-label") ?? "").trim().length > 0 ||
      (link.getAttribute("aria-labelledby") ?? "").trim().length > 0 ||
      (link.getAttribute("title") ?? "").trim().length > 0;
    if (!hasText && !hasLabel && !hasImageWithAlt(link)) {
      emptyLinks++;
    }
  }

  const invalidSet = new Set<Element>();
  for (const el of Array.from(
    state.document.querySelectorAll(
      '[aria-invalid="true"], .has-error input, .has-error select, .has-error textarea',
    ),
  )) {
    // The ALTCHA component sets aria-invalid on its own checkbox, which we do not render
    if (el.closest("altcha-widget") !== null) {
      continue;
    }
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
