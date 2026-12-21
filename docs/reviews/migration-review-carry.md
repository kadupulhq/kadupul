<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Migration review carry ledger

Snapshot: 2026-10-02. Native GitHub review history remains authoritative. This ledger carries feedback during PR restructuring; it neither resolves original feedback nor approves merging.

Note added at `44e2f7071d`: the CDEF, GPRINT, color template, aggregate template
and device template migrations are now on main, so "pending" and "deferred" below
describe the snapshot. File paths in the threads are from the original PR
branches. Several landed elsewhere:

| Path in this ledger | On main |
| --- | --- |
| `src/GraphDefinition/.../LegacyCdefEditor.php`, `Port/CdefEditor.php` | Not present; see `Application/Port/CdefStore.php` and `Infrastructure/Persistence/DbalCdefStore.php` in `src/GraphDefinition` |
| `src/ColorTemplates/...` | `src/Graphing/` (same class names for the filters and action controller) |
| `templates/color_templates/action.html.twig` | `templates/graphing/color_template_action.html.twig` |
| `src/AggregateTemplate/...` | `src/Graphing/`; the criteria, item policy and Doctrine catalog classes are not present |
| `DeviceTemplateDefinition.php`, `DeviceTemplateDefinitionController.php`, `DeviceTemplateDefinitionType.php` | `DeviceTemplateSettings.php`, `DeviceTemplateEditController.php`, `DeviceTemplateType.php` in `src/Inventory` |
| `templates/inventory/device_templates.html.twig` | Not present; the list is `templates/administration/list.html.twig` |

The intended queue is one common infrastructure PR, one batch of three to five straightforward pages, and a separate complex database concurrency PR, with at most two to three active drafts. The first page batch is About, Palette and VDEF. Color templates remain deferred to a later complex batch. Shared infrastructure: [#766](https://github.com/kadupulhq/kadupul/pull/766). Complex database integrity: [#736](https://github.com/kadupulhq/kadupul/pull/736). The three-page batch link will be recorded when published.

## Published heads and pending local checkpoints

`G` denotes a good locally verified GPG signature. Local pending checkpoints have not been published by this ledger. Exact historical proof revisions remain in their original artifacts; full combined-head verification is pending.

| Original PR | Published head | Signed local pending checkpoint | Native unresolved threads |
| --- | --- | --- | --- |
| [CDEF #658](https://github.com/kadupulhq/kadupul/pull/658) | `a9dd5909005e754a8e4e9c8ce44d8adfbf34b711` | `c5391631cb761d3f3f393356244d6c6169ff3706` (G) | 5 |
| [GPRINT #656](https://github.com/kadupulhq/kadupul/pull/656) | `439382bac4b89f0f79e7bdd4475c00651adb7520` | `a12bdb31f2bf7b04413ba9244945441fdff710a7` (G) | 6 |
| [Color templates #659](https://github.com/kadupulhq/kadupul/pull/659) | `c9fe6dec2e08c90b53327001e5e7847d0b60ea1d` | `d1cc8478890f8f78762ade6803f39906964714fb` (G) | 7 |
| [Aggregate templates #660](https://github.com/kadupulhq/kadupul/pull/660) | `b8ef959401ac129d834c2d1aad04ddd00da2d626` | `6cb620b8584ff94bc45cbdd54181468a7f9523b1` (G) | 8 |
| [Device templates #666](https://github.com/kadupulhq/kadupul/pull/666) | `b0928b7a508b2995650a0cca4fd245cd57d1fe0a` | `05c7a76c8263207b66b75af93780c74f5b2e5235` (G) | 7 |

## CDEF #658

Complex database concurrency: CDEF revision, readiness and persistent references.

Full native summaries, conversation comments, inline source context, and resolved/unresolved thread records: [PR 658 complete native review history](https://github.com/kadupulhq/kadupul/pull/658). Published head is an ancestor of the local signed checkpoint. This ledger does not publish that checkpoint or mark its verification current for a combined PR.

### Unresolved native threads

- [4150574849: This locking read does not make deletion safe against concurrent graph-item writes. Those writers assign `cdef_id` directly via `sql_save` (`graphs_items.php:134,146` and `graph_templates_items.php:172,198`) without locking or revalidating the CDEF, and `graph_templates_item` has no foreign key. A writer waiting on this range lock can continue after the delete commits and leave a dangling `cdef_id`; coordinate those writers with the CDEF row lock or enforce referential integrity.](https://github.com/kadupulhq/kadupul/pull/658#discussion_r4150574849) — native unresolved; `src/GraphDefinition/Infrastructure/Legacy/LegacyCdefEditor.php`.
- [4151190152: This API has no expected revision, so two administrators can load the same CDEF and a later stale POST will overwrite the first save after checking only the ID. That contradicts the PR's claim that new writes use revisions; carry a hash of the loaded CDEF/item state through each mutation and compare it under the transaction lock before writing.](https://github.com/kadupulhq/kadupul/pull/658#discussion_r4151190152) — native unresolved (outdated source position); `src/GraphDefinition/Application/Port/CdefEditor.php`.
- [4151191077: Special data-source labels remain in English on the French delete-confirmation page because this template renders `item.label` literally. The edit table already translates only type 4 labels; apply the same conditional here so CDEF names, custom strings, and RPN values remain unchanged.](https://github.com/kadupulhq/kadupul/pull/658#discussion_r4151191077) — native unresolved (outdated source position); `templates/graph_definition/cdef_item_delete.html.twig`.
- [4160243686: This rejects legacy POSTs before the request reaches `LegacyCdefController`, so an anonymous or realm-8-only caller receives the same 409 response as an authorized CDEF administrator. That bypasses the realm-14 authorization claimed for this compatibility entry point; unlike the Sites and Links bridges, the rejection is also invisible to the authorization sweep because the baseline says this file forwards to Symfony. Forward POST as well, authorize it in the legacy controller, and only then return the expired-form response.](https://github.com/kadupulhq/kadupul/pull/658#discussion_r4160243686) — native unresolved; `cdef.php`.
- [4160243752: The page already has a separate GET “Choose type” selector, but this second visible type selector can be changed and submitted with a value generated for the old type. Because function, operator, and CDEF choices share numeric values (for example `1`), such a submission can validate and silently reinterpret function 1 as operator 1 instead of prompting for the new type's value. Keep `type` hidden in the save form and use the GET selector to reload the matching value choices, or dynamically refresh the value control before allowing save.](https://github.com/kadupulhq/kadupul/pull/658#discussion_r4160243752) — native unresolved; `src/GraphDefinition/Infrastructure/Symfony/Form/CdefItemType.php`.

Unthreaded review bodies and conversation findings are retained in full in the archive. Their lack of a review thread is not evidence that the finding is addressed. The final PR reviewer must map each actionable finding to its fix and fresh final-head evidence.

## GPRINT #656

Complex database concurrency: GPRINT persistent-table protection and reference-writer integrity; resumed-writer failure remains actionable.

### Main workflow verification, 2026-10-14

GPRINT administration is already on main. The snapshot below remains historical feedback, not a statement that the page is still waiting to migrate. The current `GprintPresetSql` checks confirmed reads for authorization and saved filters; the legacy redirect no longer loads a preset list. New regression cases exercise silent PDO prepare, execute and late-read failures for both policy settings and saved filters, and require both ordinary and filtered redirects to avoid list queries.

The installed HTTP workflow passed 52 checks on `9f90f24c58f615f7245b70e9826e9802122bfc23` using disposable MariaDB and PHP/Apache fixtures. It covered create/edit/delete, stale revisions, CSRF, escaped names, remembered filters, selection limits, in-use deletion refusal, compatibility redirects and realm denial. This source includes the RRD proxy fix; the GPRINT production files match main `cd736628e927cd187e0b3dff6fa075066718714f`. The new focused GPRINT and retained socket-write regressions passed 30 tests and 159 assertions under PHP 8.4.25. The associated PR records verification against its published test head.

These checks support the authorization/preference-read, selection-limit, duplicate-list-query and SMTP short-write findings below. They do not establish safety for a legacy reference writer resuming after preset deletion, resolve archived GitHub threads, or verify the deferred native reference contract. That concurrency finding remains open and must stay separate from the read-path regression changes.

Full native summaries, conversation comments, inline source context, and resolved/unresolved thread records: [PR 656 complete native review history](https://github.com/kadupulhq/kadupul/pull/656). Published head is not an ancestor of the local signed checkpoint. Both native and local histories are retained; the local history has not incorporated the published history and must not overwrite it. This ledger does not publish that checkpoint or mark its verification current for a combined PR.

### Unresolved native threads

- [4150578606: The reference check does not prevent a concurrent graph-item insert under `READ COMMITTED`: when no reference exists, this `FOR UPDATE` has no gap lock, so another transaction can add `gprint_id` before the preset is deleted and leave a dangling reference (there is no foreign key). The repository's analogous dependency deletion explicitly forces `REPEATABLE READ` for this reason (`bin/legacy-device-remove.php:79`, verified across isolation levels in `tests/Symfony/removal_lock_probe.php:41-68`); do the same before this transaction.](https://github.com/kadupulhq/kadupul/pull/656#discussion_r4150578606) — native unresolved (outdated source position); `src/Graphing/Infrastructure/Legacy/LegacyGprintPresetStore.php`.
- [4152971857: The authorization path does not confirm either settings read. In silent-driver mode, a late `fetchColumn()` failure returns `false`; the `auth_method` failure is treated like a missing policy, and a failed `guest_user` read is cast to user 0, so a non-guest actor can still be authorized. Check statement creation and `errorCode()` after each fetch, as the new store does, so authorization fails closed on unconfirmed reads.](https://github.com/kadupulhq/kadupul/pull/656#discussion_r4152971857) — native unresolved (outdated source position); `src/Graphing/Infrastructure/Legacy/LegacyGprintPresetAccess.php`.
- [4152971920: The preference read likewise treats an unconfirmed statement as “no saved preference.” In silent-driver mode, either a failed `execute()` or a late fetch error returns `false`, causing the page to render defaults instead of the user’s stored filters and hiding the storage failure. Confirm execution and the post-fetch statement error before accepting `false` as an absent row.](https://github.com/kadupulhq/kadupul/pull/656#discussion_r4152971920) — native unresolved (outdated source position); `src/Graphing/Infrastructure/Legacy/LegacyGprintPresetPreferences.php`.
- [4152971963: The list offers page sizes up to 5,000 and renders a selectable checkbox for every deletable row, but this rejects any selection over 100. Selecting 101 rows through the provided UI therefore ends in a 400 response. Either enforce and explain the 100-item limit in the list UI or support the displayed page sizes consistently in both this controller and the store.](https://github.com/kadupulhq/kadupul/pull/656#discussion_r4152971963) — native unresolved (outdated source position); `src/Graphing/Infrastructure/Symfony/Controller/GprintPresetDeleteController.php`.
- [4160936121: This compatibility redirect loads and discards the entire preset page before sending the browser to the real list route. The application menu still targets `gprint_presets.php` (`include/global_arrays.php:1022,2117`), so every normal visit performs the count/list queries here and then repeats them after the redirect; the equivalent legacy Links controller redirects without probing the destination (`src/Navigation/Infrastructure/Symfony/Controller/LegacyLinksController.php:60-66`). Remove this `$list()` call and its now-unused dependency/import.](https://github.com/kadupulhq/kadupul/pull/656#discussion_r4160936121) — native unresolved; `src/Graphing/Infrastructure/Symfony/Controller/LegacyGprintPresetsController.php`.
- [4160936194: `fwrite()` may successfully write fewer bytes than requested, but this now treats every short write as a closed peer and drops the unwritten suffix. The previous helper explicitly looped over partial writes; retain that loop while keeping the new warning handler so the SMTP fixture does not truncate valid replies or fail intermittently under backpressure.](https://github.com/kadupulhq/kadupul/pull/656#discussion_r4160936194) — native unresolved; `tests/Symfony/MailTlsTest.php`.

Unthreaded review bodies and conversation findings are retained in full in the archive. Their lack of a review thread is not evidence that the finding is addressed. The final PR reviewer must map each actionable finding to its fix and fresh final-head evidence.

## Color templates #659

Deferred complex Color template migration for a later batch; preserve all feedback and proof checkpoints.

Full native summaries, conversation comments, inline source context, and resolved/unresolved thread records: [PR 659 complete native review history](https://github.com/kadupulhq/kadupul/pull/659). Published head is an ancestor of the local signed checkpoint. This ledger does not publish that checkpoint or mark its verification current for a combined PR.

### Unresolved native threads

- [4151854201: This byte-length check rejects valid multibyte searches that satisfy the field's 200-character `maxlength` (for example, 200 CJK characters). Use the same UTF-8 character counting applied to template names so browser and server limits agree.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854201) — native unresolved (outdated source position); `src/ColorTemplates/Domain/ColorTemplateFilters.php`.
- [4151854225: The confirmation snapshot contains only IDs, so a template can be renamed after the GET confirmation and the POST will silently delete or duplicate the new version. This also conflicts with the PR's stated revision requirement. Carry expected revisions in the form and revalidate them after locking the selected templates inside the mutation transaction.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854225) — native unresolved (outdated source position); `src/ColorTemplates/Infrastructure/Symfony/Controller/ColorTemplateActionController.php`.
- [4151854287: This confirmation text is inaccurate for templates referenced only by standalone aggregate graphs, which are also blocked from deletion. Mention both aggregate graphs and templates and update the translation catalogs accordingly.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854287) — native unresolved (outdated source position); `templates/color_templates/action.html.twig`.
- [4151854313: A non-deletable template may be referenced by an aggregate graph rather than an aggregate template, so this usage label can misidentify the dependency. Label both reference kinds and update the translations.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854313) — native unresolved (outdated source position); `templates/color_templates/action.html.twig`.
- [4151854350: This new `__()` source string is absent from `locales/po/cacti.pot`, so existing locale catalogs and compiled runtime MO files cannot translate the new failure path. Regenerate and merge the gettext catalogs as required by `locales/build_gettext.sh:46-56`.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854350) — native unresolved; `aggregate_graphs.php`.
- [4151854391: This new `__()` source string is absent from `locales/po/cacti.pot`, so existing locale catalogs and compiled runtime MO files cannot translate the new failure path. Regenerate and merge the gettext catalogs as required by `locales/build_gettext.sh:46-56`.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854391) — native unresolved; `aggregate_templates.php`.
- [4151854412: This new `__()` source string is absent from `locales/po/cacti.pot`, leaving the aggregate-creation failure untranslated in every compiled runtime catalog. Regenerate and merge the gettext catalogs as required by `locales/build_gettext.sh:46-56`.](https://github.com/kadupulhq/kadupul/pull/659#discussion_r4151854412) — native unresolved; `graphs.php`.

Unthreaded review bodies and conversation findings are retained in full in the archive. Their lack of a review thread is not evidence that the finding is addressed. The final PR reviewer must map each actionable finding to its fix and fresh final-head evidence.

## Aggregate templates #660

Deferred page migration; retain locale, ownership and propagation feedback and checkpoints.

Full native summaries, conversation comments, inline source context, and resolved/unresolved thread records: [PR 660 complete native review history](https://github.com/kadupulhq/kadupul/pull/660). Published head is an ancestor of the local signed checkpoint. This ledger does not publish that checkpoint or mark its verification current for a combined PR.

### Unresolved native threads

- [4152982870: `page` has no upper bound, so a valid integer such as `PHP_INT_MAX` reaches `offset()` and makes the multiplication return a float; the declared `int` return then throws a `TypeError`, producing HTTP 500 instead of the intended 400 filter response. Bound pages as the existing site/device criteria do.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4152982870) — native unresolved (outdated source position); `src/AggregateTemplate/Domain/AggregateTemplateCriteria.php`.
- [4152982950: Legacy URLs routinely contain `rows=-1` for the Default option and can contain other values from the shared `$item_rows` list (for example 10 or 25). Passing those values through makes the destination reject the request because the new criteria only allow 30, 50, or 100, so valid bookmarks/filter URLs now end in HTTP 400. Drop unsupported legacy sizes (or map them to a supported size) before redirecting.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4152982950) — native unresolved (outdated source position); `src/AggregateTemplate/Infrastructure/Symfony/Controller/LegacyAggregateTemplatesController.php`.
- [4152983008: The legacy table emits `sort_column=graphs.graphs`, not `graphs`. That valid legacy sort is currently mapped by the default arm to `name`, so bookmarked child-graph sorts silently change meaning after migration. Accept the legacy column identifier when normalizing it.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4152983008) — native unresolved (outdated source position); `src/AggregateTemplate/Infrastructure/Symfony/Controller/LegacyAggregateTemplatesController.php`.
- [4152983078: `forceSkip` is computed for VRULE/TICK/TEXTALIGN and empty COMMENT items, but this checkbox remains editable and the worker trusts the submitted `skip` boolean without recomputing the invariant. A user can therefore uncheck an item explicitly marked as forced and propagate an item the aggregate logic intended to exclude. Disable the control for forced items and enforce the same rule from trusted source-item data in the worker.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4152983078) — native unresolved; `src/AggregateTemplate/Infrastructure/Symfony/Form/AggregateTemplateItemType.php`.
- [4160951925: TICK (30) and TEXTALIGN (40) were not forced exclusions in the legacy aggregate editor: `lib/api_aggregate.php:1777-1809` leaves their skip control enabled and unchecked by default. Forcing them here removes those source items from every propagated aggregate, changing existing template behavior; only the legacy forced cases should be returned as `true`.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4160951925) — native unresolved; `src/AggregateTemplate/Domain/AggregateTemplateItemPolicy.php`.
- [4160952012: Templates with child graphs are marked non-deletable, and the Twig list omits their selection checkbox. That makes the documented/tested “unlink and preserve child graphs” delete path unreachable from the management UI; it can only be triggered by manually constructing the delete URL. Since the worker explicitly detaches these children transactionally, expose these templates as selectable for deletion.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4160952012) — native unresolved; `src/AggregateTemplate/Infrastructure/Persistence/DoctrineAggregateTemplateCatalog.php`.
- [4160952086: TEXTALIGN stores its alignment in `graph_templates_item.textalign`, but this query does not select that column and the title builder receives `text_format` instead. Consequently TEXTALIGN rows are displayed with a blank or unrelated label rather than the configured alignment; select `textalign` and use it for that graph type.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4160952086) — native unresolved; `src/AggregateTemplate/Infrastructure/Persistence/DoctrineAggregateTemplateCatalog.php`.
- [4160952151: The sentinel source ID `0` is added as a valid choice, so submitting the untouched create form passes Symfony validation. The worker then rejects source `0`, and the controller maps that ordinary input error to a 502 “outcome could not be confirmed” response. Model the prompt as a ChoiceType placeholder and add server-side positive-ID validation so a missing source returns the normal 422 form error without launching the worker.](https://github.com/kadupulhq/kadupul/pull/660#discussion_r4160952151) — native unresolved; `src/AggregateTemplate/Infrastructure/Symfony/Controller/AggregateTemplateEditController.php`.

Unthreaded review bodies and conversation findings are retained in full in the archive. Their lack of a review thread is not evidence that the finding is addressed. The final PR reviewer must map each actionable finding to its fix and fresh final-head evidence.

## Device templates #666

Deferred page migration; retain reference/validation/partial collector feedback and checkpoints.

Full native summaries, conversation comments, inline source context, and resolved/unresolved thread records: [PR 666 complete native review history](https://github.com/kadupulhq/kadupul/pull/666). Published head is an ancestor of the local signed checkpoint. This ledger does not publish that checkpoint or mark its verification current for a combined PR.

### Unresolved native threads

- [4150596609: The validator accepts names up to 255 characters, but `host_template.name` is `varchar(100)` (`cacti.sql:1986-1990`). Names from 101–255 characters will therefore fail or be truncated at persistence instead of producing the intended validation response. Cap this at 100 characters.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4150596609) — native unresolved (outdated source position); `src/Inventory/Domain/DeviceTemplateDefinition.php`.
- [4150596662: When this route is served through the supported `public/index.php` front controller, `getBaseUrl()` is `/public/index.php`, so this builds `/public/host.php`; the legacy page actually lives at the application root. Use the configured application `url_path` (as `SiteListController` does) so the device-count links work through both front controllers.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4150596662) — native unresolved (outdated source position); `src/Inventory/Infrastructure/Symfony/Controller/DeviceTemplateDefinitionController.php`.
- [4150596708: This advertises a 255-character limit even though `host_template.name` is `varchar(100)` (`cacti.sql:1986-1990`). Align the form with the storage and domain limit so users cannot submit values the database cannot preserve.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4150596708) — native unresolved (outdated source position); `src/Inventory/Infrastructure/Symfony/Form/DeviceTemplateDefinitionType.php`.
- [4150596760: Rows with devices are labeled “Deletable: No”, but their checkbox remains enabled and the new delete workflow intentionally detaches active devices and deletes the template. The displayed status now contradicts the available and tested behavior; either report these rows as deletable/remove the column, or restore the deletion restriction.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4150596760) — native unresolved (outdated source position); `templates/inventory/device_templates.html.twig`.
- [4150596810: These routes also require device-template realm 12 via `DeviceTemplateDefinitions::authorize()`, but the generated inventory records only realm 8. As a result, the HTTP sweep treats its realm-8-only `console` account as authorized and skips it (`entry_point_authorization.py:368`), so these routes do not prove that realm 12 is enforced. Extend the classifier to recognize this guard and regenerate the baseline as `ConsoleAccess realm 8 + realm 12`.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4150596810) — native unresolved (outdated source position); `tests/security/baselines/entry_points.baseline.tsv`.
- [4150596874: This regression script is not invoked by any workflow or test runner; CI currently runs only `tests/tools/test_githooks_install.sh` for hook checks (`.github/workflows/ci.yml:289-290`). Add this script to CI so the changed merge behavior is actually verified.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4150596874) — native unresolved (outdated source position); `tests/tools/test_githooks_merge.sh`.
- [4160809878: This drops the previous retry loop and treats any short `fwrite()` as a closed peer. Stream writes are allowed to return a positive byte count smaller than the requested length, so under backpressure the fixture can truncate a valid SMTP reply and make TLS tests fail nondeterministically. Keep writing the remaining suffix; return `false` only for `false` or zero-byte writes.](https://github.com/kadupulhq/kadupul/pull/666#discussion_r4160809878) — native unresolved; `tests/Symfony/MailTlsTest.php`.

Unthreaded review bodies and conversation findings are retained in full in the archive. Their lack of a review thread is not evidence that the finding is addressed. The final PR reviewer must map each actionable finding to its fix and fresh final-head evidence.

## Explicitly deferred and retained work

- The CDEF/GPRINT coexistence prototype is unpublished work in an isolated integration branch. Exact registry, native constraints, readiness routine upgrades, installer grants, destructive caller atomicity and resumed-writer integrity are deferred to the complex concurrency PR. This shared infrastructure PR does not implement or verify those constraints.
- GPRINT's resumed reference writer can create a dangling reference after deletion in the preserved genuine old-source native reproduction. Timeout-only evidence does not close this feedback. Keep the original integrity finding actionable until the complete production protocol and callers are verified.
- Existing [supporting draft #736](https://github.com/kadupulhq/kadupul/pull/736) remains a third draft initially. Its native published head in this snapshot is `b1e5c4a84c7e5580abb8410e501776e3da045163`. Its signed test fixture fix `b1e5c4a84c7e5580abb8410e501776e3da045163` has been published and verified in native GitHub records; full verification of the new head remains pending. Four earlier standalone CI failures remain diagnostic evidence.
- Aggregate and Device page migrations are deferred from the first straightforward batch. Their original native feedback, including unthreaded bodies, remains preserved here and in GitHub.
- Do not transfer resolved status from an older head to a replacement automatically. Re-read every full review summary, conversation and inline comment, map actionable items, verify the published final head and checks, then reply and resolve through native GitHub records. No merge is authorized by this ledger.

## Legacy list reachability found during #736 coverage review

Status: **planned**, retained with the deferred CDEF #658 and Color template #659 migrations.

At `44e2f7071d`, both pages are served by Symfony and their list templates no
longer disable selection for in-use records. The installed acceptance evidence
described below was not checked for this note.

The current legacy lists disable their shared selection checkbox for in-use records: `cdef.php` for graph/template use and `color_templates.php` for aggregate-template use. This also blocks selection for duplication and color synchronization. Their server handlers and rendered confirmations can be exercised directly over authenticated HTTP, but those tests do not establish that the initial list action is reachable.

The #736 installed-page tests must distinguish enabled list selections from direct handler refusal/synchronization controls and retain the existing disabled-state evidence. The later page migrations must make supported duplication/synchronization actions reachable while enforcing action-specific deletion dependency checks on the server. Acceptance requires actual rendered controls, real CSRF/session submission, selected and unselected persisted-state observations, and failure-path evidence. This record does not resolve the original migration reviews or claim that the legacy list limitation is fixed.

## Archive completeness

REST reviews, issue conversation comments and inline review comments were fetched with pagination. GraphQL review-thread and per-thread comment pagination were checked complete. Native records and retained local snapshots preserve complete bodies, original native links/identifiers, inline diff context, timestamps and thread state. They deliberately retain feedback on older source positions. Capture is a record-preservation step, not a new correctness assessment.
