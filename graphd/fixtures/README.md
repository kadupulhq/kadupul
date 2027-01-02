<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Shared golden fixtures

`golden/*.json` are `kadupul.graph.v1` messages in canonical proto3 JSON,
written by hand. They are the expected values. `golden/*.binpb` are the same
messages in the protobuf wire format, generated from the JSON once. The Rust
crate `kadupul-graph-conformance` and the PHP tests in
`tests/Symfony/GraphContract` decode the same bytes and compare with the same
JSON. `golden/manifest.json` names the message type of each pair.

JSON and binary files have no comment syntax, so the notice above covers them.

After editing a JSON file, regenerate the binaries from `graphd/`:

```sh
mise exec -- cargo run -p kadupul-graph-conformance --example golden_gen
```
