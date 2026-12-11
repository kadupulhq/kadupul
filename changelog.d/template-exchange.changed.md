- Serve template export, template import and package import through Symfony.
  Imports are uploaded, previewed and then confirmed; exports and imports need
  a POST with a CSRF token, and old links open the new pages. A package must be
  signed by a built-in key of at least 2048 bits, and its signature is checked
  before it is read.
