# Audit Search API

Analyzes the status of Search API servers and indexes.

## Why This Matters

A disabled or unreachable search server, or an index without a server, silently
breaks site search. This analyzer surfaces those problems in the audit
instead of leaving them to be found by visitors.

## What It Checks

- **Search API Servers** (scored): `SERVER_UNAVAILABLE` (error) for an
  enabled server whose backend reports itself unavailable; `SERVER_DISABLED`
  (warning) for a disabled server. Enabled and available servers are listed
  as `SERVER_OK` (information). The availability probe may open a network
  connection (for example to Solr), so its result is cached for five minutes
  and discarded when the server is edited.
- **Search API Indexes** (scored): `INDEX_DISABLED`
  (warning) for a disabled index; `INDEX_NO_SERVER` (error) for an enabled
  index without a server. Enabled indexes also show their server and indexed
  versus total item counts for information.

The score has two factors split by severity, not by section: Server
Connectivity loses 25 points per error and Configuration 10 points per warning
(minimum 0), whether the finding comes from a server or an index. Failure to
load the list of servers or indexes is reported as `SERVER_LOAD_ERROR` or
`INDEX_LOAD_ERROR`.

## Configuration

This analyzer has no settings of its own.

## Requirements

- The `search_api` module (declared dependency, together with `audit:audit`).
