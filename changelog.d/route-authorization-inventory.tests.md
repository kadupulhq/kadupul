- Fail CI on a Symfony route that neither declares `#[IsGranted]` or
  `denyAccessUnlessGranted()` nor appears in the shrink-only
  `tests/security/baselines/route_authorization.baseline.tsv`.
