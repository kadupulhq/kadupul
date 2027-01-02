// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Where a gNMI path, or a member inside a JSON_IETF subtree, sits in the
//! supported part of `openconfig-interfaces`.

use kadupul_gnmi_proto::gnmi::PathElem;
use kadupul_graph_core::value::Facet;

pub(crate) const MODULE: &str = "openconfig-interfaces";

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Container {
    State,
    Config,
}

impl Container {
    pub(crate) const fn name(self) -> &'static str {
        match self {
            Self::State => "state",
            Self::Config => "config",
        }
    }

    pub(crate) const fn facet(self) -> Facet {
        match self {
            Self::State => Facet::ObservedState,
            Self::Config => Facet::ReportedConfig,
        }
    }

    /// The supported leaves the model defines in this container.
    pub(crate) const fn leaves(self) -> &'static [Leaf] {
        match self {
            Self::State => &[
                Leaf::Name,
                Leaf::Type,
                Leaf::Mtu,
                Leaf::Description,
                Leaf::Enabled,
                Leaf::Ifindex,
                Leaf::AdminStatus,
                Leaf::OperStatus,
                Leaf::LastChange,
                Leaf::LoopbackMode,
            ],
            Self::Config => &[
                Leaf::Name,
                Leaf::Type,
                Leaf::Mtu,
                Leaf::Description,
                Leaf::Enabled,
                Leaf::LoopbackMode,
            ],
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Leaf {
    Name,
    Type,
    Mtu,
    Description,
    Enabled,
    Ifindex,
    AdminStatus,
    OperStatus,
    LastChange,
    LoopbackMode,
}

impl Leaf {
    pub(crate) const fn name(self) -> &'static str {
        match self {
            Self::Name => "name",
            Self::Type => "type",
            Self::Mtu => "mtu",
            Self::Description => "description",
            Self::Enabled => "enabled",
            Self::Ifindex => "ifindex",
            Self::AdminStatus => "admin-status",
            Self::OperStatus => "oper-status",
            Self::LastChange => "last-change",
            Self::LoopbackMode => "loopback-mode",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub(crate) enum Position {
    Root,
    Interfaces,
    /// The list itself, with no entry selected.
    List,
    Entry(String),
    /// The list key leaf beside `state` and `config`.
    Key(String),
    Container(String, Container),
    Leaf(String, Container, Leaf),
    /// Anything outside the supported profile.
    Outside,
}

/// Removes the RFC 7951 module qualifier. A member of another module is an
/// augmentation, even when its local name matches a supported one.
fn local_name(name: &str) -> Option<&str> {
    match name.split_once(':') {
        None => Some(name),
        Some((MODULE, local)) => Some(local),
        Some(_) => None,
    }
}

impl Position {
    /// The list key, for a position inside one entry.
    pub(crate) fn key(&self) -> Option<&str> {
        match self {
            Self::Entry(key) | Self::Key(key) | Self::Container(key, _) | Self::Leaf(key, _, _) => {
                Some(key)
            }
            Self::Root | Self::Interfaces | Self::List | Self::Outside => None,
        }
    }

    /// The position of child `name`, where `key` is the `name` list key if the
    /// path element carried one.
    pub(crate) fn child(&self, name: &str, key: Option<&str>) -> Self {
        let Some(name) = local_name(name) else {
            return Self::Outside;
        };
        match (self, name) {
            (Self::Root, "interfaces") => Self::Interfaces,
            (Self::Interfaces, "interface") => match key {
                None | Some("*") => Self::List,
                Some(key) => Self::Entry(key.to_owned()),
            },
            (Self::Entry(entry), "name") => Self::Key(entry.clone()),
            (Self::Entry(entry), "state") => Self::Container(entry.clone(), Container::State),
            (Self::Entry(entry), "config") => Self::Container(entry.clone(), Container::Config),
            (Self::Container(entry, container), leaf) => container
                .leaves()
                .iter()
                .find(|l| l.name() == leaf)
                .map_or(Self::Outside, |l| Self::Leaf(entry.clone(), *container, *l)),
            _ => Self::Outside,
        }
    }

    /// Resolves the concatenation of a prefix and a path.
    pub(crate) fn resolve<'a>(elems: impl IntoIterator<Item = &'a PathElem>) -> Self {
        elems.into_iter().fold(Self::Root, |position, elem| {
            position.child(&elem.name, elem.key.get("name").map(String::as_str))
        })
    }
}
