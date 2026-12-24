# Quick Form Community Blocklist

Quick Form starts in **Disabled** mode. Manage it under **Form Entries → Spam Protection**. The original Email blocking page URL continues to work. Manual exact email and domain blocks still run before content matching and are independent of the community list.

| Mode | Future submissions |
| --- | --- |
| Disabled | Runs the existing checks and accepts valid leads without loading community or local content rules. Manual **Sync now** is available. |
| Detection only | Records the first content match on the lead. Notifications, confirmations and successful-lead analytics continue normally. |
| Enforce | Requires explicit confirmation when selected. A content match is stored as spam, shows the usual submission confirmation and suppresses notifications and successful-lead analytics. |

Rules are literal, case-insensitive substrings. Match precedence is local rules, then community rules. Within each source it is email before message, ASCII rules before Unicode rules, then original rule order. Exact exclusions apply to normalized rules in either source. Other overlapping rules can still match. Unicode matching uses PCRE simple case equivalence, including the Kelvin sign and long s. Canonical composition and multi-character folding are outside the matching contract. Use one rule per line. Each local textbox accepts up to 64 KiB, 1,000 nonblank lines and 512 bytes per line. The validation ceilings for active submission fields are 254 bytes for email and 16 KiB for message.

## Storage and synchronization

The community source is [Comment Blocklist for WordPress](https://github.com/splorp/wordpress-comment-blocklist), copyright © 2011–2026 Grant Hutchinson, under the [MIT license](https://github.com/splorp/wordpress-comment-blocklist/blob/master/license.txt). Include the upstream MIT notice if redistributing a substantial portion of the list. The list is fetched over HTTPS and is stored as one exact, non-autoloaded option. Small, separate non-autoloaded options hold synchronization metadata, mode, rules and health. Matching uses one in-memory snapshot per site and request. WordPress may cache the option individually if persistent object caching is configured. The implementation uses WordPress HTTP and cron with a MySQL/MariaDB connection-level advisory lock. The design was informed by [Block List Updater](https://wordpress.org/plugins/blacklist-updater/), originally by Sergej Müller and maintained by pluginkollektiv, under GPL-2.0-or-later. The Quick Form integration follows the parent plugin's license.

The feature requires a single-site WordPress 6.6+ installation with PHP 8.2+ and a writable MySQL/MariaDB connection that supports advisory locks. The parent plugin has its own documented platform requirements. Readers can use local content rules during upstream unavailability. Automatic synchronization is due daily at 3:30 a.m. in the WordPress site time zone, including across daylight-saving changes. The first sync is due at the next 3:30 a.m. WordPress Cron needs traffic or a system cron runner to execute a due event. The admin page shows status using the small metadata option. A recorded snapshot can be stale after three days and an interrupted sync can require a retry. Manual sync is limited to once per minute.

On a transport or validation failure Quick Form keeps the last verified list. On interruption between the raw and metadata writes, a digest mismatch gives local-only matching until the next valid unconditional response reconciles the two. SHA-256 checks consistency of the stored pair. It does not authenticate the upstream publisher independently of HTTPS. DB proxies, read replicas, connection pools and persistent-cache deployments require verification on their actual stack. Use **Repair schedule** to restore a missing schedule or correct an outdated run time. Use **Sync now** to check upstream immediately. Deactivation clears its cron event and preserves settings and rules. WordPress Discussion settings are independent.

## Reviewing form entries

Moving a Spam entry to **Lead** sends its skipped notification once. This works in Quick Edit, Bulk Edit, and the entry editor. Review the original spam reason and any notification result in Submission Details. Use **Send Notification** for a lead that still needs delivery, or **Resend Notification** to intentionally send another copy using the entry's normal routing.

The **Archived** view holds entries removed from active review without deleting them. Archiving an entry or moving it directly from Archived to Lead does not trigger mail. Use the **Spam Status** header to sort the entry list in either direction.

## Automatic spam cleanup

**Form Entries → Spam Protection → Spam cleanup** has a separate opt-in switch and one checkbox per recorded spam reason. The cleanup is independent of the community blocklist mode. It permanently deletes eligible Quick Form entries in batches each day at 4:30 a.m. in the site's WordPress time zone. An entry must still have Spam status and be older than the 90-day default. For automatic reasons and **No recorded spam reason**, age is measured from the original submission. The legacy **No recorded spam reason** choice applies to entries without a recorded reason or manual move.

**Manually marked as spam** is a separate, unchecked choice. When an existing entry is moved to Spam through the entry editor, Quick Edit or Bulk Edit, only that choice can make it eligible for cleanup. The 90-day clock starts at the move, and the original automatic reason remains available for review. Editing an entry already in Spam preserves its clock. Moving it out of Spam and marking it again starts a new clock. Historical entries retain their existing classification until a new move to Spam is recorded.

Return a positive whole number from the `pwire_quick_form_spam_retention_days` filter to override the threshold in site code.

```php
add_filter( 'pwire_quick_form_spam_retention_days', static fn () => 120 );
```

An invalid override pauses deletion. Disabling cleanup removes the scheduled event and retains the checkbox selections for later use.

## Historical analysis

```sh
# Analyze leads, spam and archived entries
wp pwire quick-form blocklist analyze --status=all --limit=10000

# Analyze leads only
wp pwire quick-form blocklist analyze --status=lead --limit=10000

# Analyze spam only
wp pwire quick-form blocklist analyze --status=spam --limit=10000

# Analyze archived entries only
wp pwire quick-form blocklist analyze --status=archived --limit=10000

# Show the summary and most frequent matching rules
wp pwire quick-form blocklist analyze --status=all --limit=10000 --format=csv > /dev/null

# Continue from the last entry ID (replace 12345 with the reported ID)
wp pwire quick-form blocklist analyze --status=all --limit=10000 --after-id=12345
```

Use `.aiassistant/bin/wp-local` in this Local workspace. The default scope is leads; `all` includes leads, spam and archived entries. The limit counts entries examined. The default is 1,000 and the maximum is 10,000 per run. Continue from the last ID in the summary. Analyze uses the same rules once per invocation and can run while disabled after an explicit sync. It prints only matches and a summary of entries examined. CSV summaries go to stderr. The CSV prefix on formula-like rules is a spreadsheet safeguard. Treat the export as private because a configured literal can itself contain sensitive text. Existing stored fields can differ from what the submission matcher saw. Existing lead and spam classifications and match rates require manual review before they can inform false-positive and false-negative estimates.

## Build, check and pilot

Build from `includes/native-blocks` with the project's `npm run build` workflow. WordPress loads `build/quick-form/`. The code and its generated PHP copies travel in source control. Mode, schedule, local rules and the fetched list live in each site's database. Seed the destination independently when authorized.

Run the standalone tests and benchmark with the configured PHP interpreter. Use an actual fresh upstream file for real-source results.

```sh
php tests/php/blocklist/test-updater.php
php tests/php/blocklist/test-matcher.php
php tests/php/blocklist/benchmark-matcher.php
curl --fail --silent --show-error https://raw.githubusercontent.com/splorp/wordpress-comment-blocklist/master/blacklist.txt -o /tmp/quick-form-blacklist.txt
php tests/php/blocklist/benchmark-matcher.php /tmp/quick-form-blacklist.txt
wp eval-file tests/php/quick-form-blocklist.php
wp eval-file tests/php/quick-form-email-blocks.php
wp eval-file tests/php/quick-form-spam-retention.php
wp eval-file tests/php/quick-form-review.php
node --test tests/js/*.test.mjs
```

The blocklist WordPress test requires a Local single-site install with a verified list and disabled mode. It scopes analysis to synthetic fixtures, intercepts mail, exercises enforcement using an in-process option filter and cleans up the temporary records and schedule.

Deploy disabled only after approval. Verify autoload, cache and advisory-lock behavior on the destination. Then seed the list and enable detection for a pilot, inspect historical and new detections, add exact exclusions as needed, and review cold-request timing and memory before requesting separate enforcement approval. Select **Disabled** to roll back matching and automatic synchronization while preserving review history and settings.
