// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! A path starts at the caller's apparent root, and nothing above it appears
//! in any answer.

mod common;

use common::*;
use kadupul_graph_core::access::Effect;
use kadupul_graph_core::observation::ObservationSink;
use kadupul_graph_proto::v1;
use kadupul_graph_store::{
    Cancel, ReadRequest, RelationshipFilter, ResourceFilter, Store, StoreError,
};

const ALLOW: Effect = Effect::Allow;
const DENY: Effect = Effect::Deny;

/// `region/site/lab` and `region/site/office`, each with a node `sw1` that
/// has a port `e1`.
struct Tree {
    store: Store,
    root: String,
    region: String,
    site: String,
    lab: String,
    office: String,
    _dir: tempfile::TempDir,
}

fn populate(store: &Store, name: &str, scope: &str) -> TestResult {
    let source = create_source(store, name, scope)?;
    let both = vec![node("sw1", 100, vec![]), port("sw1", "e1", 100, vec![])];
    store.apply(batch(&source, "b1", both))?;
    Ok(())
}

impl Tree {
    fn new() -> TestResult<Self> {
        let dir = tempfile::tempdir()?;
        let store = open(dir.path())?;
        let root = store.status(&Cancel::default())?.root_scope_id;
        let region = create_scope(&store, "", "region")?;
        let site = create_scope(&store, &region, "site")?;
        let lab = create_scope(&store, &site, "lab")?;
        let office = create_scope(&store, &site, "office")?;
        populate(&store, "s1", &lab)?;
        populate(&store, "s2", &office)?;
        Ok(Self {
            store,
            root,
            region,
            site,
            lab,
            office,
            _dir: dir,
        })
    }

    fn resolve(&self, request: &ReadRequest, path: &str) -> Result<String, StoreError> {
        let got = self
            .store
            .resolve_path(request, path, &Cancel::default())?
            .resource;
        Ok(got.map(|r| r.id).unwrap_or_default())
    }

    /// Checks the paths of a scope and of its node, that every form of them
    /// resolves, and returns every answer this caller can get about them.
    fn read(&self, request: &ReadRequest, scope: &str, scope_path: &str) -> TestResult<String> {
        let (store, cancel) = (&self.store, Cancel::default());
        let filter = ResourceFilter {
            include_inactive: true,
            ..ResourceFilter::default()
        };
        let all = page(100);
        let listed = store.list_resources(request, &filter, &all, &cancel)?;
        let found = listed
            .items
            .iter()
            .find(|r| r.scope_id == scope && r.r#type == NODE);
        let found = found.ok_or("the node is not listed")?;
        let path = format!("{scope_path}:nodes/sw1");
        assert_eq!(found.path, path);
        // An alias is filed where its resource is, so it names no other scope.
        assert!(!found.aliases.is_empty());
        assert!(found.aliases.iter().all(|a| a.scope_id == scope));
        let got = store.get_resource(request, &found.id, &cancel)?;
        assert_eq!(got.resource.as_ref(), Some(found));
        let resolved = store.resolve_path(request, &path, &cancel)?;
        assert_eq!(resolved.resource.as_ref(), Some(found));
        let port = format!("{path}/ports/e1");
        let port = store.resolve_path(request, &port, &cancel)?;

        let one = store.get_scope(request, scope, &cancel)?;
        let shown = one.scope.as_ref().map(|s| s.path.as_str());
        assert_eq!(shown, Some(scope_path));
        let edges = RelationshipFilter {
            resource_id: found.id.clone(),
            outgoing: true,
            incoming: true,
            ..RelationshipFilter::default()
        };
        let edges = store.list_relationships(request, &edges, &all, &cancel)?;
        let mut answers = format!("{listed:?}{got:?}{resolved:?}{port:?}{one:?}{edges:?}");
        for parent in ["", &self.root, &self.region, &self.site, scope] {
            let below = store.list_scopes(request, parent, &all, &cancel)?;
            answers.push_str(&format!("{below:?}"));
        }
        Ok(answers)
    }
}

fn reader(grants: &[(&str, Effect, bool)]) -> ReadRequest {
    ReadRequest {
        access: access(grants),
        options: v1::ReadOptions {
            include_aliases: true,
            ..Default::default()
        },
    }
}

fn absent(answers: &str, hidden: &[&str]) {
    for text in hidden {
        assert!(!answers.contains(text), "{text} is disclosed: {answers}");
    }
}

#[test]
fn nothing_above_the_apparent_root_appears_in_an_answer() -> TestResult {
    let t = Tree::new()?;
    // One hidden ancestor below the installation root.
    let answers = t.read(&reader(&[(&t.site, ALLOW, true)]), &t.lab, "site/lab")?;
    absent(&answers, &[&t.root, &t.region, "region"]);

    // Two, hidden for lack of a grant or by a deny.
    for grants in [
        vec![(t.lab.as_str(), ALLOW, true)],
        vec![
            (t.root.as_str(), ALLOW, true),
            (t.region.as_str(), DENY, false),
            (t.site.as_str(), DENY, false),
        ],
    ] {
        let request = reader(&grants);
        let answers = t.read(&request, &t.lab, "lab")?;
        absent(&answers, &[&t.region, &t.site, "region", "site/"]);
        // What is above cannot be addressed in any form either.
        for path in [
            "region/site/lab:nodes/sw1".to_owned(),
            "site/lab:nodes/sw1".to_owned(),
            format!("{}/{}/{}:nodes/sw1", t.region, t.site, t.lab),
            format!("{}/lab:nodes/sw1", t.site),
            "nosuch:nodes/sw1".to_owned(),
        ] {
            let got = t.resolve(&request, &path);
            assert_eq!(got, Err(StoreError::NotFound), "{path}");
        }
        let by_id = t.resolve(&request, &format!("{}:nodes/sw1", t.lab))?;
        assert_eq!(by_id, t.resolve(&request, "lab:nodes/sw1")?);
    }
    Ok(())
}

#[test]
fn a_hidden_scope_inside_a_visible_chain_starts_a_new_root() -> TestResult {
    let t = Tree::new()?;
    // The region itself is visible, the site below it is not, the lab is.
    let request = reader(&[(&t.region, ALLOW, false), (&t.lab, ALLOW, true)]);
    let answers = t.read(&request, &t.lab, "lab")?;
    absent(&answers, &[&t.site, "site/", "region/"]);
    let region = t.store.get_scope(&request, &t.region, &Cancel::default())?;
    assert_eq!(region.scope.map(|s| s.path), Some("region".into()));
    for path in ["region/lab:nodes/sw1", "region/site/lab:nodes/sw1"] {
        let got = t.resolve(&request, path);
        assert_eq!(got, Err(StoreError::NotFound), "{path}");
    }
    Ok(())
}

#[test]
fn apparent_roots_with_one_name_are_written_by_identifier() -> TestResult {
    let t = Tree::new()?;
    let other = create_scope(&t.store, &t.region, "other")?;
    let twin = create_scope(&t.store, &other, "lab")?;
    let below = create_scope(&t.store, &twin, "rack")?;
    populate(&t.store, "s3", &twin)?;
    populate(&t.store, "s4", &below)?;
    let request = reader(&[
        (&t.lab, ALLOW, true),
        (&twin, ALLOW, true),
        (&t.office, ALLOW, true),
    ]);
    for (scope, path) in [
        (&t.lab, t.lab.clone()),
        (&twin, twin.clone()),
        (&below, format!("{twin}/rack")),
        (&t.office, "office".to_owned()),
    ] {
        let answers = t.read(&request, scope, &path)?;
        absent(&answers, &[&t.region, &t.site, &other]);
    }
    for path in ["lab:nodes/sw1", "lab/rack:nodes/sw1"] {
        assert_eq!(t.resolve(&request, path), Err(StoreError::NotFound));
    }
    // To a caller who sees only one of them, the name is not ambiguous, and
    // nothing says that there is another.
    let answers = t.read(&reader(&[(&t.lab, ALLOW, true)]), &t.lab, "lab")?;
    absent(&answers, &[&twin]);
    Ok(())
}

#[test]
fn an_unrestricted_caller_gets_the_full_path() -> TestResult {
    let t = Tree::new()?;
    let request = reader(&[(&t.root, ALLOW, true)]);
    t.read(&request, &t.lab, "region/site/lab")?;
    let wanted = t.resolve(&request, "region/site/lab:nodes/sw1")?;
    // Names and identifiers can be mixed.
    for path in [
        format!("{}/site/lab:nodes/sw1", t.region),
        format!("{}/{}/{}:nodes/sw1", t.region, t.site, t.lab),
    ] {
        assert_eq!(t.resolve(&request, &path)?, wanted);
    }
    for path in ["lab:nodes/sw1", "site/lab:nodes/sw1", ":nodes/sw1"] {
        assert_eq!(t.resolve(&request, path), Err(StoreError::NotFound));
    }

    // A deny beside the lab changes nothing for it.
    let request = reader(&[(&t.root, ALLOW, true), (&t.office, DENY, true)]);
    let answers = t.read(&request, &t.lab, "region/site/lab")?;
    absent(&answers, &[&t.office, "office"]);
    for path in [
        "region/site/office:nodes/sw1".to_owned(),
        format!("region/site/{}:nodes/sw1", t.office),
    ] {
        assert_eq!(t.resolve(&request, &path), Err(StoreError::NotFound));
    }
    Ok(())
}

#[test]
fn a_read_of_the_past_hides_what_is_hidden_now() -> TestResult {
    let t = Tree::new()?;
    let other = create_scope(&t.store, "", "other")?;
    let moved = v1::MoveScopeRequest {
        idempotency_key: "move".into(),
        scope_id: t.lab.clone(),
        new_parent_id: other.clone(),
        expected_revision: 1,
        ..Default::default()
    };
    let moved = t.store.move_scope(moved, &Cancel::default())?;
    let moved_at = moved.scope.ok_or("no scope")?.recorded_at_ns;
    let past = |grants: &[(&str, Effect, bool)]| {
        let mut request = reader(grants);
        request.options.effective_time_ns = moved_at - 1;
        request
    };

    let everything = [(t.root.as_str(), ALLOW, true)];
    t.read(&reader(&everything), &t.lab, "other/lab")?;
    t.read(&past(&everything), &t.lab, "region/site/lab")?;

    // Neither the old place nor the new one is visible.
    let only_lab = [(t.lab.as_str(), ALLOW, true)];
    for request in [reader(&only_lab), past(&only_lab)] {
        let answers = t.read(&request, &t.lab, "lab")?;
        absent(&answers, &[&t.region, &t.site, &other, "region", "other"]);
    }
    // The old place is, and the new one is not.
    let old_place = [(t.site.as_str(), ALLOW, true), (&t.lab, ALLOW, true)];
    let now = t.read(&reader(&old_place), &t.lab, "lab")?;
    let then = t.read(&past(&old_place), &t.lab, "site/lab")?;
    for answers in [now, then] {
        absent(&answers, &[&t.region, &other, "region", "other"]);
    }
    Ok(())
}
