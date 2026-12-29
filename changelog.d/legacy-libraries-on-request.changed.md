- Plugins can request jquery.cookie, jquery.hotkeys, TableDnD and billboard.js
  (with D3) through `html_require_legacy_js()`. Every page still loads them unless
  `KADUPUL_LEGACY_JS_ON_DEMAND` is defined. Midwinter no longer uses jquery.cookie.
