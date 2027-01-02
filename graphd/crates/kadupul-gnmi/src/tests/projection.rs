// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use kadupul_gnmi_proto::gnmi;
use kadupul_gnmi_proto::gnmi::typed_value::Value as Wire;
use kadupul_graph_core::observation::{
    Authority, PropertyObservation, PropertyValue, ResourceChange, ResourceObservation,
};
use kadupul_graph_core::value::{Facet, Value};

use super::support::*;
use crate::project::{LONG_KEY, NO_KEY, Projection, UNDECODABLE};

fn projection() -> Projection {
    Projection::new(&config(1, "/nowhere".into()))
}

fn apply(updates: Vec<gnmi::Update>) -> (Projection, Vec<ResourceObservation>) {
    let mut projection = projection();
    let out = projection.apply(&update(5, updates)).unwrap();
    (projection, out)
}

fn properties(resource: &ResourceObservation) -> &[PropertyObservation] {
    match &resource.change {
        ResourceChange::Upsert { properties, .. } => properties,
        ResourceChange::Delete => panic!("deleted"),
    }
}

fn get<'a>(resource: &'a ResourceObservation, facet: Facet, name: &str) -> &'a PropertyValue {
    &properties(resource)
        .iter()
        .find(|p| p.facet == facet && p.name == name)
        .unwrap_or_else(|| panic!("no {name}"))
        .value
}

fn state<'a>(resource: &'a ResourceObservation, name: &str) -> &'a PropertyValue {
    get(resource, Facet::ObservedState, name)
}

fn present(value: Value) -> PropertyValue {
    PropertyValue::Present(value)
}

fn leaf(name: &str, wire: Wire) -> gnmi::Update {
    value(interface("eth0", &["state", name]), wire)
}

#[test]
fn typed_scalar_leaves() {
    let (projection, out) = apply(vec![
        leaf("name", Wire::StringVal("eth0".into())),
        leaf(
            "type",
            Wire::StringVal("iana-if-type:ethernetCsmacd".into()),
        ),
        leaf("mtu", Wire::UintVal(9000)),
        leaf("ifindex", Wire::IntVal(7)),
        leaf("last-change", Wire::UintVal(u64::MAX)),
        leaf("enabled", Wire::BoolVal(true)),
        leaf("oper-status", Wire::StringVal("UP".into())),
        leaf("admin-status", Wire::JsonIetfVal(b"\"DOWN\"".to_vec())),
        leaf("description", Wire::AsciiVal("uplink".into())),
        value(interface("eth0", &["config", "mtu"]), Wire::UintVal(1500)),
    ]);
    assert_eq!(projection.skipped, 0);
    let [resource] = out.as_slice() else {
        panic!("{out:?}");
    };
    assert_eq!(resource.key.provider, "openconfig");
    assert_eq!(resource.key.kind, "yang-key");
    assert_eq!(resource.key.value, "name=eth0");
    let Authority::Resource(node) = &resource.key.authority else {
        panic!("authority");
    };
    assert_eq!(resource.parent.as_ref(), Some(node.as_ref()));
    assert_eq!(resource.schema_version, "phase1");
    assert_eq!(resource.observed_at_ns, 5);
    assert_eq!(
        state(resource, "type"),
        &present(Value::Enum("iana-if-type:ethernetCsmacd".into()))
    );
    assert_eq!(state(resource, "mtu"), &present(Value::Uint(9000)));
    assert_eq!(state(resource, "ifindex"), &present(Value::Uint(7)));
    assert_eq!(
        state(resource, "last-change"),
        &present(Value::Uint(u64::MAX))
    );
    assert_eq!(state(resource, "enabled"), &present(Value::Bool(true)));
    assert_eq!(
        state(resource, "admin-status"),
        &present(Value::Enum("DOWN".into()))
    );
    assert_eq!(
        state(resource, "description"),
        &present(Value::String("uplink".into()))
    );
    assert_eq!(
        get(resource, Facet::ReportedConfig, "mtu"),
        &present(Value::Uint(1500))
    );
    let oper = properties(resource)
        .iter()
        .find(|p| p.name == "oper-status")
        .unwrap();
    assert_eq!(oper.schema_path, "/interfaces/interface/state/oper-status");
    assert_eq!(oper.source_time_ns, 5);
}

#[test]
fn values_that_do_not_fit_are_forwarded_as_sent() {
    let list = gnmi::ScalarArray {
        element: vec![gnmi::TypedValue {
            value: Some(Wire::UintVal(1)),
        }],
    };
    let decimal = gnmi::Decimal64 {
        digits: 15,
        precision: 1,
    };
    let big = "x".repeat(70_000);
    let cases = [
        (leaf("mtu", Wire::IntVal(-1)), "mtu", Value::Int(-1)),
        (
            leaf("ifindex", Wire::DoubleVal(1.5)),
            "ifindex",
            Value::Double(1.5),
        ),
        (
            leaf("last-change", Wire::DecimalVal(decimal)),
            "last-change",
            Value::Decimal("1.5".into()),
        ),
        (
            leaf("enabled", Wire::StringVal("true".into())),
            "enabled",
            Value::String("true".into()),
        ),
        (
            leaf("description", Wire::LeaflistVal(list)),
            "description",
            Value::List(vec![Value::Uint(1)]),
        ),
        (
            leaf("oper-status", Wire::BytesVal(vec![1])),
            "oper-status",
            Value::Bytes(vec![1]),
        ),
        (
            json(interface("eth0", &["state", "mtu"]), "\"9000\""),
            "mtu",
            Value::String("9000".into()),
        ),
        // Above the model's range, which the engine's maximum catches.
        (
            json(interface("eth0", &["state", "mtu"]), "65536"),
            "mtu",
            Value::Uint(65_536),
        ),
        (
            leaf("ifindex", Wire::UintVal(1 << 32)),
            "ifindex",
            Value::Uint(1 << 32),
        ),
        (
            json(interface("eth0", &["state", "mtu"]), "18446744073709551615"),
            "mtu",
            Value::Uint(u64::MAX),
        ),
        (
            json(interface("eth0", &["state", "loopback-mode"]), "false"),
            "loopback-mode",
            Value::Bool(false),
        ),
        (
            leaf("description", Wire::StringVal(big.clone())),
            "description",
            Value::String(big),
        ),
    ];
    for (update, name, expected) in cases {
        let (projection, out) = apply(vec![update, oper("eth1", "UP")]);
        assert_eq!(projection.skipped, 0, "{name}");
        assert_eq!(state(&out[0], name), &present(expected), "{name}");
        assert_eq!(out[1].key.value, "name=eth1");
    }
}

// contracts.md, "Collection: gNMI": "When the property is known and its value
// cannot be decoded, the connector reports the property as `UNMODELED`."
#[test]
fn a_value_that_cannot_be_decoded_is_unmodeled() {
    let nested = gnmi::ScalarArray {
        element: vec![gnmi::TypedValue { value: None }],
    };
    let decimal = gnmi::Decimal64 {
        digits: 1,
        precision: 19,
    };
    let mtu = || interface("eth0", &["state", "mtu"]);
    let cases = [
        json(mtu(), "{not json"),
        json(mtu(), "null"),
        json(mtu(), "{}"),
        json(mtu(), "[1,null]"),
        leaf("mtu", Wire::LeaflistVal(nested)),
        leaf("mtu", Wire::DecimalVal(decimal)),
        gnmi::Update {
            path: Some(mtu()),
            ..Default::default()
        },
        json(interface("eth0", &["state"]), r#"{"mtu":null}"#),
    ];
    for update in cases {
        let (projection, out) = apply(vec![update.clone()]);
        assert_eq!(projection.skipped, 0, "{update:?}");
        assert_eq!(
            state(&out[0], "mtu"),
            &PropertyValue::Unmodeled,
            "{update:?}"
        );
    }
}

// "When the interface cannot be identified or stored (no key, a key longer
// than an alias may be), the update is skipped, counted".
#[test]
fn what_cannot_be_attributed_is_skipped_under_its_rule() {
    let long = "k".repeat(1_020);
    let list = || path(vec![elem("interfaces"), elem("interface")]);
    let cases = [
        (oper(&long, "UP"), LONG_KEY),
        (oper("", "UP"), NO_KEY),
        (json(list(), r#"[{"state":{}}]"#), NO_KEY),
        (json(list(), "{}"), UNDECODABLE),
        (json(interface("eth0", &[]), "{not json"), UNDECODABLE),
        (json(interface("eth0", &["state"]), "5"), UNDECODABLE),
    ];
    for (update, rule) in cases {
        let (projection, out) = apply(vec![update, oper("eth1", "UP")]);
        assert_eq!(projection.skipped, 1, "{rule}");
        assert_eq!(projection.rules.iter().collect::<Vec<_>>(), [&rule]);
        assert_eq!(out.len(), 1, "{rule}");
        assert_eq!(out[0].key.value, "name=eth1");
    }
    let longest = "k".repeat(1_019);
    let (projection, out) = apply(vec![oper(&longest, "UP")]);
    assert_eq!((projection.skipped, out.len()), (0, 1));
}

#[test]
fn json_ietf_subtrees_keep_unsigned_integers_exact() {
    let exact = [(1_u64 << 53) + 1, 1_u64 << 63, u64::MAX];
    let entries: Vec<String> = exact
        .iter()
        .enumerate()
        .map(|(i, n)| {
            format!(
                r#"{{"name":"e{i}","openconfig-interfaces:state":{{
                    "last-change":"{n}","openconfig-interfaces:mtu":1500,
                    "type":"iana-if-type:ethernetCsmacd",
                    "counters":{{"in-octets":"1"}},"vendor-x:mtu":1}},
                  "config":{{"enabled":false}},
                  "subinterfaces":{{}},
                  "openconfig-if-ethernet:ethernet":{{"state":{{"mtu":2}}}}}}"#
            )
        })
        .collect();
    let document = format!(
        r#"{{"openconfig-interfaces:interfaces":{{"interface":[{}]}}}}"#,
        entries.join(",")
    );
    let (projection, out) = apply(vec![json(path(vec![]), &document)]);
    assert_eq!(projection.skipped, 0);
    // counters, vendor-x:mtu, subinterfaces and ethernet, for each entry.
    assert_eq!(projection.ignored, 12);
    assert_eq!(out.len(), 3);
    for (resource, n) in out.iter().zip(exact) {
        assert_eq!(state(resource, "last-change"), &present(Value::Uint(n)));
        assert_eq!(state(resource, "mtu"), &present(Value::Uint(1500)));
        assert_eq!(
            get(resource, Facet::ReportedConfig, "enabled"),
            &present(Value::Bool(false))
        );
        assert_eq!(properties(resource).len(), 4);
    }
}

#[test]
fn prefix_and_path_compose_and_keys_are_opaque() {
    for key in ["Ethernet1/1", "a]b[c=d", "Port Channel 1"] {
        let mut notification = update(
            5,
            vec![json(
                path(vec![elem("openconfig-interfaces:state")]),
                r#"{"oper-status":"UP"}"#,
            )],
        );
        notification.prefix.as_mut().unwrap().elem =
            vec![elem("openconfig-interfaces:interfaces"), entry(key)];
        let out = projection().apply(&notification).unwrap();
        assert_eq!(out[0].key.value, format!("name={key}"));
        assert!(matches!(
            &out[0].change,
            ResourceChange::Upsert { name, .. } if name == key
        ));
        assert_eq!(
            state(&out[0], "oper-status"),
            &present(Value::Enum("UP".into()))
        );
    }
}

#[test]
fn outside_the_profile_emits_nothing() {
    let mut other_origin = oper("eth0", "UP");
    other_origin.path.as_mut().unwrap().origin = "cli".into();
    let (projection, out) = apply(vec![
        leaf("counters", Wire::UintVal(1)),
        value(
            interface("eth0", &["state", "counters", "in-octets"]),
            Wire::UintVal(1),
        ),
        value(
            interface("eth0", &["subinterfaces", "subinterface"]),
            Wire::UintVal(1),
        ),
        value(path(vec![elem("system")]), Wire::UintVal(1)),
        other_origin,
    ]);
    assert!(out.is_empty(), "{out:?}");
    assert_eq!(projection.ignored, 5);
    assert_eq!(projection.skipped, 0);
}

#[test]
fn another_target_is_a_protocol_error() {
    let mut notification = update(5, vec![oper("eth0", "UP")]);
    notification.prefix.as_mut().unwrap().target = "other".into();
    assert!(projection().apply(&notification).is_err());
}

fn delete(projection: &mut Projection, paths: Vec<gnmi::Path>) -> Vec<ResourceObservation> {
    let mut notification = update(9, vec![]);
    notification.delete = paths;
    projection.apply(&notification).unwrap()
}

#[test]
fn deletes_of_an_entry_a_leaf_and_a_container() {
    let mut projection = projection();
    projection
        .apply(&update(1, vec![oper("eth1", "UP")]))
        .unwrap();

    let out = delete(&mut projection, vec![interface("eth0", &[])]);
    assert_eq!(out[0].change, ResourceChange::Delete);
    assert_eq!(out[0].key.value, "name=eth0");
    assert_eq!(out[0].observed_at_ns, 9);

    let out = delete(
        &mut projection,
        vec![interface("eth1", &["state", "oper-status"])],
    );
    assert_eq!(properties(&out[0]).len(), 1);
    assert_eq!(state(&out[0], "oper-status"), &PropertyValue::Deleted);

    for (container, count) in [("state", 10), ("config", 6)] {
        let out = delete(&mut projection, vec![interface("eth1", &[container])]);
        assert_eq!(properties(&out[0]).len(), count);
        assert!(
            properties(&out[0])
                .iter()
                .all(|p| p.value == PropertyValue::Deleted)
        );
    }

    projection
        .apply(&update(1, vec![oper("eth2", "UP")]))
        .unwrap();
    let out = delete(
        &mut projection,
        vec![
            interface("eth2", &["state", "oper-status"]),
            interface("eth2", &[]),
        ],
    );
    assert_eq!(out.len(), 1, "a leaf delete must not revive the entry");
    assert_eq!(out[0].change, ResourceChange::Delete);
}

#[test]
fn a_delete_of_the_list_names_only_entries_seen() {
    let mut projection = projection();
    let list = path(vec![elem("interfaces"), elem("interface")]);
    assert!(delete(&mut projection, vec![list.clone()]).is_empty());
    projection
        .apply(&update(1, vec![oper("b", "UP"), oper("a", "UP")]))
        .unwrap();
    let out = delete(&mut projection, vec![list.clone()]);
    let keys: Vec<_> = out.iter().map(|r| r.key.value.as_str()).collect();
    assert_eq!(keys, ["name=a", "name=b"]);
    assert_eq!(deletes(&out), 2);
    assert!(delete(&mut projection, vec![list]).is_empty());
}

#[test]
fn an_unstructured_path_is_not_read_as_the_root() {
    let mut projection = projection();
    projection.apply(&update(1, vec![oper("a", "UP")])).unwrap();
    let legacy = gnmi::Path {
        element: vec!["interfaces".into()],
        ..Default::default()
    };
    assert!(delete(&mut projection, vec![legacy]).is_empty());
}

#[test]
fn a_delete_applies_before_the_updates_beside_it() {
    let mut notification = update(
        9,
        vec![oper("eth0", "UP"), oper("eth0", "DOWN"), oper("eth1", "UP")],
    );
    notification.delete = vec![
        interface("eth0", &[]),
        interface("eth1", &["state", "oper-status"]),
        interface("eth1", &["state", "mtu"]),
    ];
    let mut projection = projection();
    projection
        .apply(&update(1, vec![oper("eth1", "UP")]))
        .unwrap();
    let out = projection.apply(&notification).unwrap();
    assert_eq!(out.len(), 3);
    assert_eq!(out[0].change, ResourceChange::Delete);
    assert_eq!(out[1].key.value, "name=eth0");
    // The last of two updates to one path wins.
    assert_eq!(
        state(&out[1], "oper-status"),
        &present(Value::Enum("DOWN".into()))
    );
    assert_eq!(
        state(&out[2], "oper-status"),
        &present(Value::Enum("UP".into()))
    );
    assert_eq!(state(&out[2], "mtu"), &PropertyValue::Deleted);
}
