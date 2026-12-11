- Fail static analysis when `src/` passes SQL built from a runtime value to
  DBAL, PDO or the query builder. Existing findings are listed in
  `phpstan-sql-baseline.neon`, which may only shrink (ADR 0014).
