// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Turns data tree leaves into gNMI notifications.

use std::collections::BTreeMap;

use kadupul_gnmi_proto::gnmi::{Encoding, Notification, Path, TypedValue, Update, typed_value};
use serde_json::{Map, Value};

use crate::path::{Elem, to_proto};
use crate::scenario::Emission;
use crate::schema::Kind;
use crate::sim::Leaf;

/// How one RPC wants its answers.
#[derive(Debug, Clone)]
pub struct Style {
    pub encoding: Encoding,
    pub emission: Emission,
    pub atomic: bool,
    /// Echoed in every prefix when the request set it.
    pub target: String,
}

impl Style {
    #[must_use]
    pub fn prefix(&self, elems: &[Elem]) -> Path {
        Path {
            origin: crate::service::ORIGIN.into(),
            target: self.target.clone(),
            ..to_proto(elems)
        }
    }

    fn containers(&self) -> bool {
        self.emission == Emission::Container && self.encoding != Encoding::Proto
    }
}

/// The list entry, or the top container, that a leaf belongs to.
#[must_use]
pub fn entity(path: &[Elem]) -> &[Elem] {
    let end = path
        .iter()
        .position(|e| !e.keys.is_empty())
        .map_or(1, |i| i + 1);
    path.get(..end).unwrap_or(path)
}

/// Leaves borrowed from the data tree.
pub type Selected<'a> = Vec<(&'a [Elem], &'a Leaf)>;

/// Notifications for the given leaves, which `pattern_len` path elements
/// selected. `time` overrides the leaves' own change times.
#[must_use]
pub fn notifications(
    leaves: &[(&[Elem], &Leaf)],
    pattern_len: usize,
    style: &Style,
    time: Option<i64>,
) -> Vec<Notification> {
    if style.containers() {
        containers(leaves, pattern_len, style, time)
    } else {
        individual(leaves, style, time)
    }
}

/// One notification per entity and change time, one update per leaf. An
/// atomic entity is one notification holding all its leaves.
fn individual(leaves: &[(&[Elem], &Leaf)], style: &Style, time: Option<i64>) -> Vec<Notification> {
    let mut groups: BTreeMap<(&[Elem], i64), Selected<'_>> = BTreeMap::new();
    for (path, leaf) in leaves {
        let root = entity(path);
        let stamp = time.unwrap_or(if style.atomic { 0 } else { leaf.time_ns });
        groups.entry((root, stamp)).or_default().push((path, leaf));
    }
    groups
        .into_iter()
        .map(|((root, stamp), members)| {
            let newest = members.iter().map(|(_, l)| l.time_ns).max().unwrap_or(0);
            Notification {
                timestamp: if stamp == 0 { newest } else { stamp },
                prefix: Some(style.prefix(root)),
                update: members
                    .iter()
                    .map(|(path, leaf)| update(&path[root.len()..], scalar(leaf, style)))
                    .collect(),
                delete: Vec::new(),
                atomic: style.atomic,
            }
        })
        .collect()
}

/// One notification per subtree: the entity, or the deeper node the request
/// named.
fn containers(
    leaves: &[(&[Elem], &Leaf)],
    pattern_len: usize,
    style: &Style,
    time: Option<i64>,
) -> Vec<Notification> {
    let mut groups: BTreeMap<&[Elem], Selected<'_>> = BTreeMap::new();
    for (path, leaf) in leaves {
        let depth = entity(path).len().max(pattern_len);
        groups
            .entry(&path[..depth.min(path.len())])
            .or_default()
            .push((path, leaf));
    }
    groups
        .into_iter()
        .map(|(root, members)| {
            let entity_len = entity(root).len();
            let prefix = &root[..entity_len - 1];
            let value = match members.as_slice() {
                // The request named a leaf: the bare value.
                [(path, leaf)] if path.len() == root.len() => scalar(leaf, style),
                _ => object(root, &members, style),
            };
            Notification {
                timestamp: time
                    .unwrap_or_else(|| members.iter().map(|(_, l)| l.time_ns).max().unwrap_or(0)),
                prefix: Some(style.prefix(prefix)),
                update: vec![update(&root[prefix.len()..], value)],
                delete: Vec::new(),
                atomic: style.atomic,
            }
        })
        .collect()
}

fn update(path: &[Elem], val: TypedValue) -> Update {
    Update {
        path: Some(to_proto(path)),
        val: Some(val),
        ..Update::default()
    }
}

fn object(root: &[Elem], members: &[(&[Elem], &Leaf)], style: &Style) -> TypedValue {
    let module = match root.first().map(|e| e.name.as_str()) {
        Some("system") => "openconfig-system",
        _ => "openconfig-interfaces",
    };
    let mut top = Map::new();
    for (path, leaf) in members {
        let relative = &path[root.len()..];
        let Some((last, parents)) = relative.split_last() else {
            continue;
        };
        let mut node = &mut top;
        for (depth, elem) in parents.iter().enumerate() {
            let name = member(module, &elem.name, depth, style);
            let child = node
                .entry(name)
                .or_insert_with(|| Value::Object(Map::new()));
            let Value::Object(map) = child else {
                return json(Value::Null, style);
            };
            node = map;
        }
        node.insert(
            member(module, &last.name, parents.len(), style),
            leaf.json.clone(),
        );
    }
    json(Value::Object(top), style)
}

/// RFC 7951 section 4: top-level members are qualified by module name.
fn member(module: &str, name: &str, depth: usize, style: &Style) -> String {
    if depth == 0 && style.encoding == Encoding::JsonIetf {
        format!("{module}:{name}")
    } else {
        name.to_owned()
    }
}

fn json(value: Value, style: &Style) -> TypedValue {
    let bytes = value.to_string().into_bytes();
    TypedValue {
        value: Some(if style.encoding == Encoding::Json {
            typed_value::Value::JsonVal(bytes)
        } else {
            typed_value::Value::JsonIetfVal(bytes)
        }),
    }
}

fn scalar(leaf: &Leaf, style: &Style) -> TypedValue {
    if style.encoding != Encoding::Proto {
        return json(leaf.json.clone(), style);
    }
    let value = match (&leaf.json, leaf.kind) {
        (Value::Bool(b), _) => Some(typed_value::Value::BoolVal(*b)),
        (Value::Number(n), _) => n.as_u64().map(typed_value::Value::UintVal),
        (Value::String(s), Kind::Uint64) => s.parse().ok().map(typed_value::Value::UintVal),
        (Value::String(s), _) => Some(typed_value::Value::StringVal(s.clone())),
        _ => None,
    };
    TypedValue { value }
}
