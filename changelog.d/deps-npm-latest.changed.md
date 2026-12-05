- Update the bundled browser libraries to jQuery 4.1.0, billboard.js 4.1.5 and
  pace.js 1.3.1, and the test tools to fast-check 4.11.0 and Playwright 1.65.2.
  pace.js 1.3.1 ignores prototype keys in `paceOptions` and reads `data-pace-*`
  options only from `script` elements. Git-based installs must rerun
  `npm ci && npm run build` after pulling this change.
