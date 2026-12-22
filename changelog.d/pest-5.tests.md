- Run the tests on Pest 5 and PHPUnit 13. Tests load the application's own
  Symfony packages, not the copies the test runner brings.
- Read, merge and compose the coverage reports of PHPUnit 13's coverage
  library. The changed-line mutation report again leaves out lines that only a
  child process covered.
