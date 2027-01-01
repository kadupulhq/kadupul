# Kadupul Graph

Kadupul Graph is the unified, permission-aware, temporal infrastructure graph
that Kadupul's modules and external applications use to identify and navigate
resources. A Rust daemon, `kadupul-graphd`, owns the graph; the Symfony
application owns identity, permission policy and every public interface.

| Document | What it is |
| --- | --- |
| [contracts.md](contracts.md) | The platform contract: identifiers, types, time, identity, scopes and access, the RPC boundary, collection and the public API |
| [brief.md](brief.md) | The product brief the work was given, unchanged |
| [requirements.md](requirements.md) | Every requirement with a stable ID, its phase and its status |
| [baseline.md](baseline.md) | The repository at the starting revision and the keep/replace/remove matrix |
| [reference-designs.md](reference-designs.md) | Patterns adopted, adapted or rejected from OpenConfig, Azure, Microsoft Graph, Google Cloud and AWS |
| [graphd.md](graphd.md) | Running and configuring the daemon |
| [api.md](api.md) | The `/v1/graph` routes and the console commands |
| [testing.md](testing.md) | The simulator, fixtures, acceptance scenario and how to run them |
| [performance.md](performance.md) | What is measured, the commands and the recorded baselines |
| [store-evaluation.md](store-evaluation.md) | The measurement behind the store choice |
| [ledger.md](ledger.md) | Progress, reviews, evidence and gate outcomes by phase |

Decisions are in [the ADRs](../adr/README.md) from 0017. The wire contract is
[`graphd/proto`](../../graphd/proto/kadupul/graph/v1).
