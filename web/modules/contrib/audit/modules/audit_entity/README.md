# Audit Entity

Analyzes content volume by entity type, bundle and language: empty bundles,
unpublished-only bundles, revision bloat and translation gaps.

## Why This Matters

Empty or abandoned bundles are structure nobody uses. Unlimited revisions grow
the database and slow down saves. Translated content that stays far behind
the default language gives visitors a half-empty site.

## What It Checks

Entity types without storage (such as `contact_message`) and a fixed list of
technical types (`file`, `path_alias`, `redirect`, `menu_link_content`,
`webform_submission`, `shortcut` and similar) are skipped.

- **Empty Bundles** (weight 25): bundles with fewer entities than the
  threshold (`BUNDLE_EMPTY`, warning). The score is the percentage of
  non-empty bundles.
- **Unpublished-Only Bundles** (weight 20): bundles with content but nothing
  published (`BUNDLE_ALL_UNPUBLISHED`, warning). Costs at most 50 points.
- **Revision Bloat** (weight 25): entities with at least the revision
  threshold (`REVISION_EXCESSIVE`: warning, error above twice the threshold).
  Each one costs 5 points. Entity labels are shown only if the viewer may see
  them; otherwise the report shows "Entity #ID".
- **Revision Table Size** (weight 15): total size of this site's revision
  tables against the size threshold: 100 below it, 70 below twice the
  threshold, 40 above.
- **Translation Coverage** (weight 15): on multilingual sites, languages
  whose content covers less than the minimum percentage of the default
  language (`TRANSLATION_INCOMPLETE`, error below 50%, otherwise warning).
  The minimum is 80, or `audit_i18n.settings:min_translation_percentage` when
  the i18n audit sets it.
- **Entity Summary**, **Revision Table Sizes** (informational): all entity
  types, bundles and counts, and the size of each revision table.

## Configuration

- Empty bundle threshold (`empty_bundle_threshold`, default 1): minimum
  entities for a bundle not to be empty.
- Bundles allowed to be empty (`ignored_bundles`, default empty): one
  `entity_type:bundle` per line, or `entity_type:*` for all bundles of a type
  (for example `commerce_order:*`).
- Node revision threshold (`revision_threshold_node`, default 100).
- Paragraph revision threshold (`revision_threshold_paragraph`, default 50).
  Other entity types use 50.
- Revision tables size threshold (`revision_table_size_threshold_mb`, default
  100 MB).

## Acknowledging Findings

Bundles listed in **Bundles allowed to be empty** are shown as acknowledged
information, with the reason, and are left out of the empty bundles score.
