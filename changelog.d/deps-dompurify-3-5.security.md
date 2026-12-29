- Update the bundled DOMPurify to 3.5.2, which includes the upstream 3.5.0
  and 3.5.2 security fixes. Kadupul's local sanitizer hardening is carried forward.
  Git-based installs must rerun `npm ci && npm run build` after pulling this
  change.
