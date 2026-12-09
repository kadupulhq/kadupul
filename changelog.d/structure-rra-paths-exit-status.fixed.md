- Make `cli/structure_rra_paths.php` exit with a non-zero status when it refuses
  to run or fails to create a directory, move a file or set its ownership. It
  exited with status 0 in each of those cases.
