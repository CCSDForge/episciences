import { always } from "@antithesishq/bombadil";
import { a11yStats } from "./a11y-stats.ts";

// Strict WCAG 2.1 AA assertions enabled via PROFILE=a11y.
export const noUnlabeledIconButtons = always(
  () => a11yStats.current.unlabeledIconButtons === 0,
);

export const noEmptyLinks = always(() => a11yStats.current.emptyLinks === 0);

export const hasMainHeading = always(
  () => a11yStats.current.missingMainHeading === 0,
);
