# Third-party protocol definitions

Files under this directory are unmodified copies of upstream protocol
definitions. Rust crates compile them at build time. They are not Kadupul
contracts and no PHP code is generated from them.

| Path | Upstream | Pin | SHA-256 | License |
| --- | --- | --- | --- | --- |
| `github.com/openconfig/gnmi/proto/gnmi/gnmi.proto` | [openconfig/gnmi](https://github.com/openconfig/gnmi) | tag `v0.14.1`, commit `8b7dd494c4f6ff517431965d662621d8884bad0f` | `45abf90bfee289544e2430c8ce1b5b10e4f851736a508ddba54d3cf12e82f7b7` | Apache-2.0 |
| `github.com/openconfig/gnmi/proto/gnmi_ext/gnmi_ext.proto` | same | same | `b0e96bd0c540cf249512783ee5abeb3f0d05805115f18c7d714ac90316981e2e` | Apache-2.0 |

The license text is in [`LICENSES/Apache-2.0.txt`](../../../LICENSES/Apache-2.0.txt).
The directory layout mirrors the upstream import path because `gnmi.proto`
imports `github.com/openconfig/gnmi/proto/gnmi_ext/gnmi_ext.proto`.

To update: fetch both files at the new tag's commit, replace them without
edits, update the pin and checksums in this table, and rebuild. The build of
`kadupul-gnmi-proto` fails when a checksum in its build script does not match.
