// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The Rust contract types decode the shared bytes to the hand-written values.

// A failed step in a test is a failed test.
#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]

use kadupul_graph_conformance::{
    access_context, golden_dir, list_resources_response, manifest, resource, value_list,
};
use kadupul_graph_proto::v1::{
    AccessContext, ListResourcesResponse, Resource, ValueList, value::Kind,
};
use prost::Message;
use serde_json::Value as Json;

fn load<T: Message + Default>(name: &str) -> (T, Vec<u8>, Json) {
    let bytes = std::fs::read(golden_dir().join(format!("{name}.binpb"))).unwrap();
    let text = std::fs::read_to_string(golden_dir().join(format!("{name}.json"))).unwrap();
    let message = T::decode(bytes.as_slice()).unwrap();
    (message, bytes, serde_json::from_str(&text).unwrap())
}

fn check<T: Message + Default>(name: &str, render: fn(&T) -> Json) -> T {
    let (message, bytes, expected) = load::<T>(name);
    assert_eq!(render(&message), expected, "{name}");
    assert_eq!(
        message.encode_to_vec(),
        bytes,
        "{name} re-encodes differently"
    );
    message
}

#[test]
fn every_fixture_in_the_manifest_is_checked_here() {
    let mut names: Vec<String> = manifest().unwrap().into_iter().map(|(n, _)| n).collect();
    names.sort();
    assert_eq!(
        names,
        [
            "access_context",
            "list_resources_response",
            "resource",
            "values"
        ]
    );
}

#[test]
fn values_keep_every_kind_exactly() {
    let message: ValueList = check("values", value_list);
    let kinds: Vec<Kind> = message.values.into_iter().filter_map(|v| v.kind).collect();
    // Written out here too, so the comparison does not rest on one renderer.
    assert_eq!(
        kinds[..9],
        [
            Kind::UintValue(0),
            Kind::UintValue((1 << 53) + 1),
            Kind::UintValue(1 << 63),
            Kind::UintValue(u64::MAX),
            Kind::UintValue((1 << 63) - 1),
            Kind::IntValue(-1),
            Kind::IntValue(0),
            Kind::IntValue(i64::MIN),
            Kind::IntValue(i64::MAX),
        ]
    );
    assert!(kinds.contains(&Kind::BoolValue(false)), "presence of false");
    assert!(kinds.contains(&Kind::StringValue(String::new())));
    assert!(kinds.contains(&Kind::BytesValue(vec![0, 0xff, 0x10, 0x80])));
}

#[test]
fn a_resource_keeps_every_state_and_facet() {
    let message: Resource = check("resource", resource);
    let mut states: Vec<i32> = message.properties.iter().map(|p| p.state).collect();
    let mut facets: Vec<i32> = message.properties.iter().map(|p| p.facet).collect();
    for list in [&mut states, &mut facets] {
        list.sort_unstable();
        list.dedup();
    }
    assert_eq!(states, [1, 2, 3, 4, 5]);
    assert_eq!(facets, [1, 2, 3, 4]);
    assert_eq!(message.revision, (1 << 63) + 1);
}

#[test]
fn an_access_context_is_preserved() {
    let message: AccessContext = check("access_context", access_context);
    assert_eq!(message.policy_version, 1 << 63);
}

#[test]
fn a_list_response_is_preserved() {
    let message: ListResourcesResponse = check("list_resources_response", list_resources_response);
    assert_eq!(message.resources[1].revision, u64::MAX);
    assert_eq!(message.metadata.unwrap().position, 9_007_199_254_740_993);
}

#[test]
fn the_comparison_can_fail() {
    let (mut message, _, expected) = load::<ValueList>("values");
    message.values[3].kind = Some(Kind::UintValue(u64::MAX - 1));
    assert_ne!(value_list(&message), expected);
}
