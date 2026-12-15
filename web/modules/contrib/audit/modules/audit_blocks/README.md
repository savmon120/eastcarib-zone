# Audit Blocks

Analyzes placed blocks, their cache configuration and the custom block types.

## Why This Matters

A block with `max-age: 0` is rebuilt on every request and, because the
max-age bubbles up, can make the whole page uncacheable. Disabled blocks that
stay placed are clutter that is easy to forget.

## What It Checks

- **Cache Configuration** (weight 60): enabled block placements whose cache
  max-age is 0 (`BLOCK_NO_CACHE`, warning). The score drops by 1.5 points for
  each percent of enabled blocks without cache.
- **Disabled Blocks** (weight 40): block placements that are disabled
  (`BLOCK_DISABLED`, warning). Each one costs 10 points, with a floor of 40.
- **Custom Block Types** (informational): inventory of Block Content types
  with their block count. Reported as `NO_BLOCK_CONTENT_MODULE` when that
  module is not enabled.
- **Block Inventory** (informational): all placements with theme, region,
  plugin type and cache statistics.

## Configuration

In Audit Settings:

- Blocks allowed to have no cache (`ignored_blocks`): block placements that
  are uncacheable on purpose (for example Search API facet blocks), one block
  ID (the machine name of the placement, such as `facetsblock`) per line.
  They are listed as acknowledged information and do not affect the score.
  The Block Inventory keeps showing their real max-age.

## Acknowledging Findings

Only the **Blocks allowed to have no cache** list above applies; it covers
the `BLOCK_NO_CACHE` finding. Disabled block findings are not affected.

## Requirements

Depends on the core Block module. Block Content is optional and only needed
for the block types inventory.
