import { extract } from "@antithesishq/bombadil/browser";

const ENTER_KEY_CODE = 13;

interface Point {
  x: number;
  y: number;
}

// Read the attribute: form.method is hidden by a field named "method", as in
// the form switching an editorial page to edit mode.
function isPost(form: HTMLFormElement | null): boolean {
  return form?.getAttribute("method")?.toLowerCase() === "post";
}

const isTypingInPostForm = extract((state) => {
  const element = state.document.activeElement;
  // Enter in a textarea only inserts a line break
  return element instanceof HTMLInputElement && isPost(element.form);
});

const postSubmitAreas = extract((state) =>
  Array.from(
    state.document.querySelectorAll(
      'button, input[type="submit"], input[type="image"]',
    ),
  )
    .filter(
      (el) =>
        (el instanceof HTMLButtonElement || el instanceof HTMLInputElement) &&
        (el.type === "submit" || el.type === "image") &&
        (isPost(el.form) ||
          el.getAttribute("formmethod")?.toLowerCase() === "post"),
    )
    .map((el) => {
      const { left, top, right, bottom } = el.getBoundingClientRect();
      return { left, top, right, bottom };
    })
    .filter(({ left, top, right, bottom }) => right > left && bottom > top),
);

/**
 * Whether a default Bombadil action would submit a POST form: Enter in one of
 * its inputs, or a click on one of its submit buttons, whatever its label.
 */
export function submitsPostForm(action: unknown): boolean {
  if (!action || typeof action !== "object") {
    return false;
  }
  const { PressKey, Click, DoubleClick } = action as {
    PressKey?: { code: number };
    Click?: { point: Point };
    DoubleClick?: { point: Point };
  };
  if (PressKey) {
    return PressKey.code === ENTER_KEY_CODE && isTypingInPostForm.current;
  }
  const point = (Click ?? DoubleClick)?.point;
  if (!point) {
    return false;
  }
  return postSubmitAreas.current.some(
    ({ left, top, right, bottom }) =>
      point.x >= left &&
      point.x <= right &&
      point.y >= top &&
      point.y <= bottom,
  );
}
