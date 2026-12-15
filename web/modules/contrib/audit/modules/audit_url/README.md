# Audit URL

Analyzes URL aliases and redirects for loops, collisions, broken targets and
route shadowing.

## Why This Matters

Redirect loops make a URL unreachable, broken redirect targets and stale
aliases return 404 pages, and colliding aliases serve different content from
the same URL. All of them hurt visitors and search engine indexing.

## What It Checks

The Redirect and Path Alias modules are detected at runtime and only the
applicable groups run. Weights below are the base values; they are rescaled
to 100% over the checks that are active.

- **Redirect loops** (32): cycles in the redirect graph, from a redirect to
  itself to longer chains (`REDIRECT_LOOP`).
- **Redirect broken destinations** (13): enabled redirects whose target cannot
  be resolved, such as a deleted entity, a missing route or an unknown
  internal path (`REDIRECT_BROKEN`). Fragments and query strings in the
  destination are ignored when resolving it.
- **Redirect duplicate sources** (5): one source mapped by several enabled
  redirects (`REDIRECT_DUPLICATE_SOURCE`).
- **Alias duplicates** (25): the same alias for several system paths
  (`ALIAS_COLLISION`) and several aliases for one system path
  (`ALIAS_DUPLICATE_PER_ENTITY`).
- **Alias route shadowing** (10): aliases that collide with a static route,
  such as `/user/login` (`ALIAS_ROUTE_SHADOW`).
- **Alias broken targets** (10): aliases pointing to a deleted entity
  (`ALIAS_STALE`). Unpublished entities are not flagged.
- **Alias formatting issues** (3): empty aliases, no leading slash, `//` or
  more than 128 characters (`ALIAS_MALFORMED`).
- **Alias / redirect conflicts** (2, needs both modules): a path that is both
  a redirect source and an alias in overlapping languages, so the redirect
  never fires (`ALIAS_REDIRECT_CONFLICT`). A redirect to the same target as
  the alias is a notice that does not lower the score.
- **Overview** (not scored): totals and per-check scores.

Aliases and redirects are read in chunks of 5,000 rows, so large sites do not
exhaust memory; each findings table shows at most 100 items.

## Configuration

This audit has no settings.

## Requirements

At least one of the Redirect module (redirect checks) or the core Path Alias
module (alias checks). Without both, the audit reports a requirement warning
and has nothing to check.
