# Tenant Data Isolation and Product Deletion Remediation Report

**Prepared:** 2026-12-03  
**Scope:** Repository-level review of the tenant/branch isolation changes and the reported cross-tenant product deletion defect.  
**Overall status:** **Code remediation verified for the reviewed paths; production remediation and data recovery are not verified.**

## Executive summary

The code fixes for the reviewed tenant/branch isolation paths and the critical
product-deletion bug are present in the repository. The reported deletion fix
(`2a33aad6`) is an ancestor of both tracked release branches. Its targeted
cross-tenant deletion/restoration regression passed locally. A read-only
security revalidation approved the reviewed isolation changes, with a
non-security operational note about the intentionally non-reversible retail
package tenant cutover.

This does **not** establish that production is fixed. The incident report says
production was running image `sha-5ef62ef`, immediately before the deletion fix.
That live image claim was not independently checked in this review: GitHub CLI
was unauthenticated, and no production environment was accessed. Production
must be considered **potentially vulnerable until the running image is
verified**.

The report also cites 354 soft-deleted cross-tenant rows. No production data
audit or restore was performed, so neither the current count nor recovery
status is independently confirmed. This is a bounded code review, not proof
that every endpoint, job, cache, or offline-client path in the whole system is
leak-free.

## Findings and remediation status

| Issue | Code remediation | Verification | Operational status |
|---|---|---|---|
| Product updates/deletes/restores keyed by tenant-local `product_code` | Scoped product lookup is retained; writes use the physical product `id` key. Force deletion targets the selected row, and retail-setting cleanup is organization-scoped. | Targeted delete/restore regression passed: 1 test, 8 assertions. | Production image not verified or deployed by this review. |
| Product-code relations potentially resolving products from another organization or incompatible branch | Reviewed relations constrain organization and compatible branch context; missing required tenant context fails closed in the reviewed paths. | Included in the bounded security revalidation, which found no remaining exploitable cross-tenant/branch issue in the reviewed diff. | No full-application audit performed. |
| Retail package settings shared by colliding product codes | Settings are associated with tenant/product identity and scoped on reads/writes. The updated cutover copies each old global setting into a separate row for every matching tenant/product, then permits independent edits. | Ambiguous cutover regression passed locally: 4 focused retail tests, 35 assertions. | The updated cutover still must be deployed and run in production. Its rollback intentionally fails rather than merging tenant-specific settings and risking data loss. |
| Branch access to price history and AI price-history lookups | Price-history rows carry branch context; reviewed reads and writes resolve products within organization and accessible branch scope. | AI and tenant price-history focused regressions passed in prior verification recorded in the work log. | No claim beyond the reviewed routes/tools. |
| Branch access to hospitality recipes, ingredients, stock deduction, and COGS | Recipe reads/writes use branch context; branch-limited users cannot modify or delete organization-wide recipes. Ingredient/product and stock/report paths apply compatible branch constraints. | Hospitality isolation regressions passed: 2 tests, 10 assertions. | Bounded review only; not a complete audit of all hospitality workflows. |
| Hospitality schema snapshot missing recipe tables | Recipe and ingredient tables were added to the schema snapshot; migration guards prevent duplicate table creation when the base schema already created them. | Snapshot and migration paths were reviewed; focused hospitality tests passed. | No known outstanding schema finding in the reviewed changes. |
| Product deletion collateral already soft-deleted in production | No production restoration was attempted. | The reported rows remain unverified here. | Requires a separate read-only candidate audit, verified backup, and approval before any restore. |

## Product deletion fix evidence

The product controller first resolves the product through the caller's scoped
catalog lookup. For soft deletion and restoration, it temporarily changes the
Eloquent key from the tenant-local product code to the physical row ID. This
prevents Laravel from issuing a mutation against every tenant row with the same
product code:

- [ProductController.php](../../app/Http/Controllers/Api/V1/ProductController.php)
- [TenantCatalogCodesPerOrganizationTest.php](../../tests/Feature/TenantCatalogCodesPerOrganizationTest.php)

The regression creates products in separate organizations with the same code,
deletes one, verifies the other remains active, restores the selected product,
and verifies both records are active. It passed locally in the testing
environment.

The reported fix commit is present in the ancestry of both tracked branches.
At the time of this review, local/remote `master` was `864634ae` and
`origin/main` was `aa84afe0`. These repository refs prove code presence, **not**
that any particular image was built or deployed.

## Required production closure checks

Do not mark the incident fully closed until all of the following are verified:

1. Confirm the production workload's currently running image tag and immutable
   digest/SHA. Do not rely only on a Git branch or a mutable image tag.
2. Build/publish from the intended release branch at a commit containing
   `2a33aad6` (or a descendant). Confirm the Smoke and Critical CI results for
   that exact source SHA; the Docker Publish workflow itself only builds and
   publishes the image.
3. Confirm the downstream deployment workflow completed for that image and
   verify the image actually running in production reports the expected SHA.
   The repository's [Docker Publish workflow](../../.github/workflows/docker-publish.yml)
   dispatches deployment to `chegelawrence/centrixerpk3setup`.
4. Perform a separate **read-only** audit of candidate soft deletions. Group
   by product code, deleter, and deletion timestamp; identify groups spanning
   organizations; then verify the actor's organization and the original
   product state at the event time. Matching timestamps alone are not proof
   that a row is collateral.
5. Before any restore, take and verify a restorable backup. Restore only
   cross-tenant collateral rows confirmed by the audit, excluding the product
   intentionally deleted in the actor's own organization. Record the reviewed
   candidate set and the approved recovery result.
6. Run broader Smoke/Critical and relevant feature tests, then conduct
   additional endpoint/job/cache/offline reviews before making a system-wide
   “no data leakage” claim.

## Review limitations

- Production database, deployment state, and Kubernetes workload were not
  accessed or changed.
- GitHub Actions/deployment runs could not be checked because GitHub CLI was
  unauthenticated in the review environment.
- No production data was restored, and no recovery SQL was executed.
- The oracle security revalidation approved the reviewed isolation changes;
  it did not certify the entire application.
- No code commit or push was performed as part of this report.
- Follow-up to the original cutover decision: legacy shared package settings
  are now copied to each matching tenant/product row by Stage B; this preserves
  the old visible values while preventing shared runtime settings. Production
  remains unchanged until that migration is deployed and executed.

## Related records

- [Tenant catalog isolation work log](./WORKLOG_2026-12-02_TENANT-CATALOG-ISOLATION.md)
- [Retail package tenant cutover runbook](./RETAIL-PACKAGE-TENANT-CUTOVER.md)
