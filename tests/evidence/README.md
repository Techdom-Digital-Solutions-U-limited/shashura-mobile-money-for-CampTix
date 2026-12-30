# Test evidence for 1.0.6 (issues #64 and #66)

Raw output of the runs, captured 2026-12-14. Nothing here is edited.

| File | What it is |
| --- | --- |
| `plugin_mocked_suite.txt` | `php bin/test.php`, the mocked unit suite (exit 0). |
| `plugin_refund_e2e.txt` | `tests/integration/refund_e2e.php`: real WordPress, real CampTix 2.0.0, this plugin, local Shashura gateway (sandbox). |
| `plugin_lookup_e2e.txt` | `tests/integration/lookup_e2e.php`: same, with the current CampTix from WordPress/wordcamp.org (it has `reconcile_payment()`). |
| `plugin_gateway_db_after_refund_e2e.txt` | Gateway database after the refund run: reversals per transaction. |

## How to reproduce
1. Run the Shashura gateway locally (see the gateway repo, `tests/refund_idempotency`) and create the fixtures with `php fx.php setup`.
2. Point `SHASMOMO_FIXTURE` at the generated `fx.json`; optionally `WP_LOAD` and `GW_LOCAL`.
3. Run the integration scripts from the WordPress root: `php path/to/tests/integration/refund_e2e.php`.

The integration scripts are local sandbox tools. They create and delete their own test posts, and must never be pointed at a production site.

## Limits
- The sandbox cannot reach MTN or Airtel. Payouts end FAILED ("Unsupported Network"); a confirmed payout (TS) is simulated with a signed `transaction.refunded` webhook in the gateway's payload shape.
- CampTix's own PHPUnit suite has not been run (the WordPress test library is not installed here).
- Scenario "two identical-value refunds do not cross-apply" is covered by the mocked suite only.
- `plugin_lookup_e2e.txt` shows a PHP warning from CampTix core (`camptix.php`, `post_title` on null) while it renders a timeout email for a test order. It comes from CampTix, not this plugin, and did not affect any check.
