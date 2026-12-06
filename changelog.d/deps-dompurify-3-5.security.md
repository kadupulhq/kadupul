- Update the bundled DOMPurify to 3.5.1, which includes the upstream 3.5.0
  security fixes. Kadupul's local sanitizer hardening is carried forward.
  Git-based installs must rerun `npm ci && npm run build` after pulling this
  change.
