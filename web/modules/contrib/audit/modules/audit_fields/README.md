# Audit Fields

Analyzes the field structure of content entity types and bundles: unused and
orphaned fields, field visibility, help texts and the number of fields, view
modes and form modes per bundle.

## Why This Matters

Too many fields on a content type makes editing confusing and slows down
page rendering. Fields that aren't displayed anywhere may be unnecessary
and should be reviewed.

## What It Checks

A fixed list of technical entity types (`file`, `path_alias`, `redirect`,
`menu_link_content`, `shortcut` and similar) is skipped.

- **Unused Fields** (weight 30): fields hidden in every view mode and every
  form mode (`FIELD_UNUSED`, warning). Each costs 10 points.
- **Orphaned Field Storages** (15): field storages without a field instance
  on any bundle (`ORPHANED_FIELD_STORAGE`, warning). Each costs 8 points.
- **Field Visibility** (15): fields missing only from the view modes
  (`FIELD_NOT_DISPLAYED`) or only from the form modes (`FIELD_NOT_IN_FORM`),
  as notices. Each costs 2 points, down to a floor of 70.
- **Field Count** (20): bundles over the limit (`FIELDS_OVER_LIMIT`, warning,
  10 points) or more than 20% over it (`FIELDS_CRITICAL`, error, 25 points).
- **View Modes** (8) and **Form Modes** (5): the same rule for the number of
  active view modes and form modes (`VIEW_MODES_*`, `FORM_MODES_*`).
- **Missing Field Descriptions** (7): configurable fields without help text
  (`MISSING_FIELD_DESCRIPTION`, notice). Each costs 2 points.
- **Display Architecture**, **Field Inventory** (informational): formatter
  settings per field and view mode, and entity types, bundles and field counts.

## Configuration

In Audit Settings, you can adjust the thresholds:

- Maximum fields per bundle (`max_fields_per_bundle`, default: 30)
- Maximum view modes per bundle (`max_view_modes`, default: 5)
- Maximum form modes per bundle (`max_form_modes`, default: 2)
- Fields allowed to be hidden (`ignored_fields`): fields hidden in every view
  mode or form mode on purpose (values read in preprocess or templates,
  rendered through Views, or kept as data), one per line as
  `entity_type:bundle:field_name`. Use `*` as the bundle for all bundles
  (for example `paragraph:*:field_anchor`). They are listed as acknowledged
  information and do not affect the score.

## Acknowledging Findings

Only the **Fields allowed to be hidden** list above applies; it covers the
unused field and field visibility findings.

## Requirements

Depends on the core Field module.
