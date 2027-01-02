// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Scoped human-readable paths: `<scope>/<scope>:<collection>/<name>/...`.
//!
//! The scope part is empty for the installation root. Every segment is
//! percent-encoded, so `/`, `:` and `%` inside a name never act as
//! separators.

use std::fmt::Write as _;

/// A parsed path. Segments hold decoded text.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ScopedPath {
    /// Scope names from the child of the installation root down.
    pub scopes: Vec<String>,
    /// `(collection, name)` pairs from the outermost resource in.
    pub resources: Vec<(String, String)>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum PathError {
    /// There is no `:` between the scope part and the resource part.
    MissingSeparator,
    EmptySegment,
    /// The resource part is not a list of collection and name pairs.
    UnpairedSegment,
    /// A reserved character was not percent-encoded, a percent escape is
    /// malformed, or the decoded bytes are not UTF-8.
    BadEncoding,
}

impl std::fmt::Display for PathError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(match self {
            Self::MissingSeparator => "the path has no ':' after its scope part",
            Self::EmptySegment => "the path has an empty segment",
            Self::UnpairedSegment => "the path must name a resource as <collection>/<name>",
            Self::BadEncoding => "a path segment is not valid percent-encoded UTF-8",
        })
    }
}

impl std::error::Error for PathError {}

/// Percent-encodes one segment; RFC 3986 unreserved characters stay literal.
#[must_use]
pub fn encode_segment(segment: &str) -> String {
    let mut out = String::with_capacity(segment.len());
    for byte in segment.bytes() {
        if is_unreserved(byte) {
            out.push(char::from(byte));
        } else {
            // Writing to a String cannot fail.
            let _ = write!(out, "%{byte:02X}");
        }
    }
    out
}

/// Joins encoded scope names with `/`. The installation root is empty.
#[must_use]
pub fn encode_scope_path<S: AsRef<str>>(scopes: &[S]) -> String {
    scopes
        .iter()
        .map(|name| encode_segment(name.as_ref()))
        .collect::<Vec<_>>()
        .join("/")
}

fn is_unreserved(byte: u8) -> bool {
    byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'.' | b'_' | b'~')
}

fn decode_segment(segment: &str) -> Result<String, PathError> {
    if segment.is_empty() {
        return Err(PathError::EmptySegment);
    }
    let mut out = Vec::with_capacity(segment.len());
    let mut bytes = segment.bytes();
    while let Some(byte) = bytes.next() {
        if byte == b'%' {
            let high = bytes.next().and_then(hex).ok_or(PathError::BadEncoding)?;
            let low = bytes.next().and_then(hex).ok_or(PathError::BadEncoding)?;
            out.push(high << 4 | low);
        } else if is_unreserved(byte) {
            out.push(byte);
        } else {
            return Err(PathError::BadEncoding);
        }
    }
    String::from_utf8(out).map_err(|_| PathError::BadEncoding)
}

fn hex(byte: u8) -> Option<u8> {
    char::from(byte)
        .to_digit(16)
        .and_then(|digit| u8::try_from(digit).ok())
}

impl ScopedPath {
    /// Parses a resource path. A path that names only a scope is refused.
    pub fn parse(text: &str) -> Result<Self, PathError> {
        let (scope, resource) = text.split_once(':').ok_or(PathError::MissingSeparator)?;
        let scopes = if scope.is_empty() {
            Vec::new()
        } else {
            scope
                .split('/')
                .map(decode_segment)
                .collect::<Result<_, _>>()?
        };
        let mut resources = Vec::new();
        let mut segments = resource.split('/');
        while let Some(collection) = segments.next() {
            let collection = decode_segment(collection)?;
            let name = segments.next().ok_or(PathError::UnpairedSegment)?;
            resources.push((collection, decode_segment(name)?));
        }
        Ok(Self { scopes, resources })
    }

    #[must_use]
    pub fn encode(&self) -> String {
        let resources: Vec<String> = self
            .resources
            .iter()
            .map(|(collection, name)| {
                format!("{}/{}", encode_segment(collection), encode_segment(name))
            })
            .collect();
        format!(
            "{}:{}",
            encode_scope_path(&self.scopes),
            resources.join("/")
        )
    }
}

#[cfg(test)]
mod tests {
    use proptest::prelude::*;

    use super::*;

    fn path(scopes: &[&str], resources: &[(&str, &str)]) -> ScopedPath {
        ScopedPath {
            scopes: scopes.iter().map(ToString::to_string).collect(),
            resources: resources
                .iter()
                .map(|(c, n)| (c.to_string(), n.to_string()))
                .collect(),
        }
    }

    #[test]
    fn encodes_as_the_contract_shows() {
        let interface = path(
            &["emea", "lab 1"],
            &[("nodes", "sw1"), ("interfaces", "Ethernet1/1")],
        );
        assert_eq!(
            interface.encode(),
            "emea/lab%201:nodes/sw1/interfaces/Ethernet1%2F1"
        );
        assert_eq!(path(&[], &[("nodes", "sw1")]).encode(), ":nodes/sw1");
        assert_eq!(
            path(&["a:b%"], &[("nodes", "é~x")]).encode(),
            "a%3Ab%25:nodes/%C3%A9~x"
        );
    }

    #[test]
    fn refuses_malformed_paths() {
        for (text, error) in [
            ("nodes/sw1", PathError::MissingSeparator),
            ("lab", PathError::MissingSeparator),
            ("lab:", PathError::EmptySegment),
            (":nodes", PathError::UnpairedSegment),
            (":nodes/", PathError::EmptySegment),
            (":nodes/sw1/", PathError::EmptySegment),
            ("/lab:nodes/sw1", PathError::EmptySegment),
            ("lab//x:nodes/sw1", PathError::EmptySegment),
            (":nodes/sw1/interfaces", PathError::UnpairedSegment),
            (":nodes/a:b", PathError::BadEncoding),
            (":nodes/a b", PathError::BadEncoding),
            (":nodes/%", PathError::BadEncoding),
            (":nodes/%2", PathError::BadEncoding),
            (":nodes/%+1", PathError::BadEncoding),
            (":nodes/%FF", PathError::BadEncoding),
            (":nodes/é", PathError::BadEncoding),
        ] {
            assert_eq!(ScopedPath::parse(text), Err(error), "{text:?}");
        }
    }

    proptest! {
        #[test]
        fn round_trips(
            scopes in prop::collection::vec("(?s).{1,12}", 0..5),
            resources in prop::collection::vec(("(?s).{1,12}", "(?s).{1,12}"), 1..4),
        ) {
            let original = ScopedPath { scopes, resources };
            let text = original.encode();
            prop_assert_eq!(text.matches(':').count(), 1);
            prop_assert_eq!(ScopedPath::parse(&text), Ok(original));
        }

        #[test]
        fn parsing_never_panics(text in "(?s).{0,40}") {
            if let Ok(parsed) = ScopedPath::parse(&text) {
                prop_assert_eq!(ScopedPath::parse(&parsed.encode()), Ok(parsed));
            }
        }
    }
}
