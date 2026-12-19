// Bootstrap 3.2.0 JS, self-hosted via webpack. Kept at 3.2.0 (not the 3.3.7 used for the CSS in
// app.js) to match the version already in production: aliased in package.json as
// "bootstrap-legacy-js" so it can coexist with the 3.3.7 CSS package.
// Attaches its plugins ($.fn.modal, $.fn.tooltip, ...) to the global jQuery (see addExternals in
// webpack.config.mjs). Rendered right after the jquery entry by
// Episciences_View_Helper_JQuery_Container, only on pages that require the legacy library; the
// other pages use public/js/components/ui-compat.js for the Bootstrap data attributes.
import 'bootstrap-legacy-js/dist/js/bootstrap.min.js';
