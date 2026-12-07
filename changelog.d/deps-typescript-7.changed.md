- Compile the browser modules under `frontend/` with TypeScript 7.0.2, the
  native compiler. The emitted JavaScript is unchanged. TypeScript 7 installs
  a platform-specific compiler package, so `npm ci` must run on the platform
  that runs `npm run build`.
