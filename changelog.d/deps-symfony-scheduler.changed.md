- Update symfony/scheduler to 7.4.24. When a worker takes over the row-cache
  cleanup schedule after another worker held it, the cleanup now runs once
  straight away for the last missed five-minute tick instead of waiting for the
  next one. A scheduler checkpoint that the cache cannot save now fails the
  worker instead of being skipped.
