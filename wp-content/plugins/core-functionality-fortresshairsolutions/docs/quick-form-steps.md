# Optional Quick Form steps

Quick Form can divide its fields into steps using `step-break` layout controls. The plugin contains a disabled `step-break-1` example in `fields-config.php`, but its key is deliberately absent from `order`. It therefore does not appear in the editor and does not change existing forms.

To make a break available on a particular installation:

1. Add `step-break-1` to the registry's `order` between the fields that should surround the break. Keep the field's default `enabled` value `false` unless the project explicitly needs a different default. Bump `PWIRE_QUICK_FORM_CONFIG_VERSION` when changing the effective registry and follow its acknowledgement conventions.
2. In the editor, enable that break for the particular form. To use several breaks, add uniquely named `step-break` definitions and position their keys in `order`.
3. Build the native blocks and verify the form's editor, front-end, submission, notifications and analytics using the project's normal validation and permission rules.

Breaks are layout controls, not submitted fields. With JavaScript, Next validates the current step, Back retains entered values, and errors from the server reveal the relevant step. Leading, trailing and consecutive breaks do not create empty steps. Without JavaScript, fields remain visible together and the normal form submission remains available.

The feature was adapted from the multi-step implementation in `genesisreversemortgages`; its site-specific fields and theme overrides were not copied. Test the default configuration with `tests/php/quick-form-steps.php` using the local WP-CLI wrapper. `tests/js/quick-form-steps.cjs` uses the project Playwright wrapper to exercise synthetic forms against both source and built JavaScript, without sending a real submission.
