# Audit Menu

Analyzes menu structure: depth, disabled links and empty menus.

## Why This Matters

Deeply nested menus are hard to use, disabled links pile up as dead weight,
and a menu with no enabled links is usually a leftover. The report shows where
the navigation structure needs attention.

## What It Checks

One scored section, "Menu Analysis", made of three weighted factors:

- **Menu Depth** (40%): share of menus with a link deeper than the maximum
  recommended depth. Each offending enabled link raises
  `MENU_EXCESSIVE_DEPTH` (warning). Top-level links are at depth 1.
- **Disabled Menu Items** (30%): percentage of links that are disabled. Only
  custom links and module links the site overrode count; links a module ships
  disabled are ignored.
- **Empty Menus** (30%): share of menus without any enabled link. Each one
  raises `MENU_EMPTY` (error).

The report also lists every analyzed menu with its link counts and depth.

## Configuration

- **Maximum recommended menu depth** (`max_menu_depth`, default `4`): links
  deeper than this are flagged, and menus deeper than it are highlighted in
  the summary table.
- **Excluded menus** (`excluded_menus`, default `admin`): menu machine names
  left out of the audit, one per line. The Administration menu is generated
  by modules such as Admin Toolbar, so its depth is not a site decision.
