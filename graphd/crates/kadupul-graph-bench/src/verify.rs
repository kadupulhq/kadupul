// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Compares a whole store with the workload, from a process that did not
//! write it.

use std::collections::HashSet;

use kadupul_graph_core::access::{Access, Effect, Grant};
use kadupul_graph_core::value::Facet;
use kadupul_graph_proto::v1;
use kadupul_graph_store::{Cancel, Page, ReadRequest, ResourceFilter, Store, value_to_proto};
use serde_json::{Value as Json, json};

use crate::Result;
use crate::env::{Work, count};
use crate::workload::{INTERFACE, Model, NODE, PROPERTIES, Profile, leaf_index};

/// Fails unless the store holds exactly the first so many batches, where that
/// number covers every acknowledged one. Since everything is compared, a part
/// of a further batch cannot go unnoticed.
pub fn verify(work: &Work) -> Result<Json> {
    let profile: Profile = work.read("profile.json")?;
    // Recovers the log a killed writer left.
    let store = work.open_store(false)?;
    let db = work.open_sql()?;
    let keys: HashSet<String> = db
        .prepare("SELECT idempotency_key FROM applied_batch")?
        .query_map([], |row| row.get(0))?
        .collect::<std::result::Result<_, _>>()?;

    let mut model = Model::new(&profile);
    let mut order = Vec::new();
    for planned in profile.plan() {
        if order.len() < keys.len() {
            if !keys.contains(&planned.key) {
                return Err(
                    format!("batch {} is missing and a later one is not", planned.key).into(),
                );
            }
            model.apply(&planned);
        }
        order.push(planned.key);
    }
    if keys.len() > order.len() {
        return Err("the store holds a batch that was never sent".into());
    }

    let acknowledged = if work.acks().exists() {
        check_acknowledged(work, &order, keys.len(), store.position())?
    } else {
        let ingest: Json = work.read("ingest.json")?;
        if keys.len() != order.len() || ingest["position"].as_u64() > Some(store.position()) {
            return Err("the store does not hold every batch".into());
        }
        order.len()
    };

    let properties = compare(&profile, &model, &store)?;
    let (expected, interfaces) = model.counts();
    let resources = (interfaces + model.nodes) as u64;
    for (what, sql, want) in [
        ("properties", "", expected as u64),
        ("resources", "SELECT COUNT(*) FROM resource", resources),
        ("headers", "SELECT COUNT(*) FROM version", resources),
        (
            "believed property rows",
            "SELECT COUNT(*) FROM fact WHERE recorded_to = 9223372036854775807",
            model.believed,
        ),
        (
            "journal entries",
            "SELECT COUNT(*) FROM journal",
            store.position(),
        ),
    ] {
        let got = if sql.is_empty() {
            properties
        } else {
            count(&db, sql)?
        };
        if got != want {
            return Err(format!("{what}: {got} in the store, {want} expected").into());
        }
    }
    Ok(json!({
        "batches_sent_in_full_run": order.len(),
        "batches_acknowledged": acknowledged,
        "batches_durable": keys.len(),
        "resources": resources,
        "properties_compared": properties,
    }))
}

fn check_acknowledged(
    work: &Work,
    order: &[String],
    durable: usize,
    position: u64,
) -> Result<usize> {
    let text = std::fs::read_to_string(work.acks())?;
    // The kill can cut the last line; a batch whose line is not whole was not
    // acknowledged on record.
    let whole = text.rsplit_once('\n').map_or("", |(whole, _)| whole);
    let mut acknowledged = 0;
    for line in whole.lines() {
        let (key, at) = line.split_once(' ').ok_or("a malformed acknowledgement")?;
        if order.get(acknowledged).map(String::as_str) != Some(key) {
            return Err(format!("batch {key} was acknowledged out of order").into());
        }
        acknowledged += 1;
        if acknowledged > durable {
            return Err(format!("batch {key} was acknowledged and is not in the store").into());
        }
        if at.parse::<u64>()? > position {
            return Err(format!("position {at} was acknowledged and is gone").into());
        }
    }
    // The writer sends the next batch only after the acknowledgement of the
    // last one, so at most one is in doubt.
    if durable > acknowledged + 1 {
        return Err(
            format!("{durable} batches are durable and {acknowledged} acknowledged").into(),
        );
    }
    Ok(acknowledged)
}

/// Reads every resource through the store and compares every property value.
/// Returns the number of properties.
fn compare(profile: &Profile, model: &Model, store: &Store) -> Result<u64> {
    let root = store.status(&Cancel::default())?.root_scope_id;
    let request = ReadRequest {
        access: Access::new([Grant {
            scope_id: root,
            effect: Effect::Allow,
            inherit: true,
        }]),
        ..Default::default()
    };
    let filter = ResourceFilter {
        include_inactive: true,
        ..Default::default()
    };
    let mut page = Page {
        after: String::new(),
        size: 500,
        max_bytes: 64 << 20,
    };
    let (mut nodes, mut properties) = (HashSet::new(), 0);
    let mut interfaces = HashSet::new();
    loop {
        let listed = store.list_resources(&request, &filter, &page, &Cancel::default())?;
        for resource in &listed.items {
            let wrong = |why: &str| format!("{}: {why}", resource.path);
            if resource.lifecycle() != v1::Lifecycle::Active {
                return Err(wrong("is not active").into());
            }
            match (resource.r#type.as_str(), profile.locate(&resource.path)) {
                (NODE, Some((node, None))) if resource.properties.is_empty() => {
                    nodes.insert(node);
                }
                (INTERFACE, Some((_, Some(interface)))) => {
                    if !interfaces.insert(interface) {
                        return Err(wrong("is stored twice").into());
                    }
                    compare_properties(profile, model, interface, resource)
                        .map_err(|e| wrong(&e))?;
                    properties += resource.properties.len() as u64;
                }
                _ => return Err(wrong("was never sent").into()),
            }
        }
        match listed.next {
            Some(next) => page.after = next,
            None => break,
        }
    }
    if nodes.len() != model.nodes {
        return Err(format!(
            "{} nodes in the store, {} expected",
            nodes.len(),
            model.nodes
        )
        .into());
    }
    Ok(properties)
}

fn compare_properties(
    profile: &Profile,
    model: &Model,
    interface: usize,
    resource: &v1::Resource,
) -> std::result::Result<(), String> {
    let mut seen = [false; PROPERTIES];
    for property in &resource.properties {
        let facet = match property.facet() {
            v1::Facet::ReportedConfig => Facet::ReportedConfig,
            v1::Facet::ObservedState => Facet::ObservedState,
            _ => return Err(format!("{} has a facet that was never sent", property.name)),
        };
        let leaf = leaf_index(facet, &property.name)
            .filter(|leaf| !std::mem::replace(&mut seen[*leaf], true))
            .ok_or_else(|| format!("{} is unknown or stored twice", property.name))?;
        let want = model
            .version(interface, leaf)
            .map(|version| value_to_proto(&profile.value(interface, leaf, version)));
        if property.state() != v1::PropertyState::Present || property.value != want {
            return Err(format!(
                "{} {facet:?} is {:?}, {want:?} expected",
                property.name, property.value
            ));
        }
    }
    let missing = (0..PROPERTIES).find(|l| !seen[*l] && model.version(interface, *l).is_some());
    match missing {
        Some(leaf) => Err(format!("property number {leaf} is missing")),
        None => Ok(()),
    }
}
