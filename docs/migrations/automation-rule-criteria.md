<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Automation rule criteria editor

Slice A.1 of the automation rules batch (`automation-rules-batch.md`), main only.
It adds the native criteria page of a graph rule and the native editor for its
Device Selection criteria. The legacy page `automation_graph_rules.php` is
unchanged and keeps serving Graph Creation criteria, the previews and the single
rule removal until the later slices.

## What moved

| Screen | Route | Notes |
| --- | --- | --- |
| Criteria page | `GET /automation/graph-rules/{id}/criteria` | Device Selection and Graph Creation tables in sequence order; Graph Creation rows link to the legacy item screens |
| Add and edit a Device Selection criterion | `/automation/graph-rules/{id}/criteria/device/new`, `.../device/{item}/edit` | operation, field, operator, pattern |
| Move | `POST .../device/{item}/move/{up\|down}` | |
| Delete | `.../device/{item}/delete` (GET confirmation, POST) | |

The rule settings screen links to the criteria page instead of the legacy detail
page. The criteria page links to the legacy page for the matching devices and
graphs previews. The administration list still links rule names to the legacy page.

## Shared pieces

The store, forms and templates serve all four criteria kinds (`RuleCriteriaKind`):
Device Selection, Graph Creation, Object Selection and Tree Creation. This slice wires
only Device Selection; the store is tested for all four so the later slices add
controllers and field choices only.

- `RuleCriteriaStore` (`DbalRuleCriteriaStore`): reads, saves, moves and deletes,
  scoped to the rule and kind. Every write runs in one audited primary-collector
  transaction (`AuditedPrimaryWrite`), rechecks the account and realm 23 under lock,
  locks the rule row first, then compares the criterion's revision or the list's
  order digest.
- `RuleFieldChoices` (`DbalRuleFieldChoices`): the host template and host columns
  `global_item_edit()` offered, with the legacy `ht.`, `h.`, `gt.` and `gtg.` prefixes
  that `build_rule_item_filter()` reads.
- `RuleCriteriaGate`: console actor, Automation realm and rule lookup for every
  screen: 401, 403, 404 or 502 before anything else is read.

## Behavior that matches legacy

The `AutomationRuleWriterDatabaseTest` scenarios (legacy) and
`RuleCriteriaStoreDatabaseTest` (this store, MariaDB) assert the same rows: a new
criterion takes `MAX(sequence) + 1` of its list, an edit keeps its sequence, the
shared match table keeps graph rules (`rule_type` 1) and tree rules (3) apart, a
move swaps the criterion with its neighbour. No plugin hook fires on either path. The redirect after a
save, move or removal returns to the rule's criteria, as legacy returned to the rule.

## Old graph rule actions

`automation_graph_rules.php` no longer writes Device Selection criteria, so only one
path writes them. An old Device Selection form posted again, and an old move or
removal naming `rule_type=1`, answer 409 with `Cache-Control: private, no-store` and
write nothing; an old Device Selection item link redirects to the Symfony editor
(`app.php/automation/graph-rules/{id}/criteria/device/{item}/edit` or `.../new`). The
legacy detail page links to the criteria page instead of listing the Device Selection
table. Graph Creation criteria are still written by the legacy page.

## Intentional differences

- A right bracket is stored without field, operator or pattern. Legacy stored what was
  posted; only the page's script blanked the inputs.
- A stored field that is no longer offered still displays (labelled "Unknown") and an
  unchanged re-submit is accepted; only a change to a new value the page did not offer
  is refused, as is putting the stored value on another criterion.
- Only the offered host template and host columns are accepted. Legacy also accepted
  columns of `graph_local` and `graph_templates_graph` and the `gl.` prefix.
- Text with control characters or over 255 characters is refused (422); legacy let
  the database truncate or fail. A stored operation outside the known values reads
  as none on the next save.
- The rule row lock serializes Symfony writers only. The legacy page takes no lock, so
  a legacy move and a Symfony move of one list at the same moment can leave duplicate
  or gapped sequences, as two legacy users could; the next Symfony move renumbers.
- A field the page did not offer is refused (422). Legacy stored a match field with
  stray characters as typed (`h.hostname'`).
- A criterion of another rule or kind is 404 (a move of one too). Legacy moved, deleted or re-parented
  it when the request named another rule.
- Moves and deletes are POST with a Symfony CSRF token and the shown order digest
  or revision; a stale one is 409.
- A move numbers the whole list from 1 in its new order, settling ties by ID (the order the list shows, and the one the database returns for equal sequences). Legacy swapped two sequence
  numbers, which moved nothing when two criteria shared a number.
- The field drop-down labels show the Doctrine type (`string(100)`) instead of the
  MySQL column type (`varchar(100)`).
- The list is full at sequence 65535 (the unsigned smallint column), which legacy
  would have wrapped or truncated.

## Verification

- `RuleCriteriaStoreTest` (SQLite): reads per kind, scoping, revisions, appends for
  all four kinds, edits, stale, missing and revoked saves, a full list, unconfirmed
  writes, moves with ties and edges, deletes.
- `RuleCriteriaStoreDatabaseTest` (MariaDB): the legacy scenarios through the store,
  with locking reads, the InnoDB and primary-collector checks and the isolation level.
- `RuleCriteriaRoutesTest`: 401 and 403 before any read, escaping, CSRF and
  extra-field refusal, unoffered fields, 404, 409, 422 and 502 outcomes, the store
  calls made, a three-read budget at 60 criteria, a subdirectory install, French through
  the user preference and the refusal of every route on an offline collector.
- `RuleCriteriaDomainTest`: validation, the enums, the digests and the field choices.

## Deployment and rollback

No schema or dependency change. Deploy the application, templates and catalogs
together (a new `automation_rule` translation domain and three CSRF token IDs in
`config/packages/framework.yaml`). Reverting restores the link to the legacy page;
rows written by either path stay valid.
