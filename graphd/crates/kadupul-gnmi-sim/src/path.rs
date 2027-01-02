// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Data tree paths: the structured form of gNMI `Path` and the string form
//! used by the control channel.

use std::collections::BTreeMap;

use kadupul_gnmi_proto::gnmi::{Path, PathElem};

/// One path element. A list element carries its keys.
#[derive(Debug, Clone, PartialEq, Eq, PartialOrd, Ord)]
pub struct Elem {
    pub name: String,
    pub keys: BTreeMap<String, String>,
}

impl Elem {
    #[must_use]
    pub fn new(name: &str) -> Self {
        Self {
            name: name.to_owned(),
            keys: BTreeMap::new(),
        }
    }

    #[must_use]
    pub fn keyed(name: &str, key: &str, value: &str) -> Self {
        let mut elem = Self::new(name);
        elem.keys.insert(key.to_owned(), value.to_owned());
        elem
    }

    /// True when this element, used as a pattern, selects `data`. A key the
    /// pattern omits, or gives as `*`, selects every value.
    #[must_use]
    pub fn selects(&self, data: &Self) -> bool {
        self.name == data.name
            && self
                .keys
                .iter()
                .all(|(k, v)| v == "*" || data.keys.get(k) == Some(v))
    }
}

/// True when `pattern` selects `data` itself or an ancestor of it.
#[must_use]
pub fn covers(pattern: &[Elem], data: &[Elem]) -> bool {
    pattern.len() <= data.len() && pattern.iter().zip(data).all(|(p, d)| p.selects(d))
}

/// True when one of the two paths contains the other.
#[must_use]
pub fn overlaps(pattern: &[Elem], data: &[Elem]) -> bool {
    pattern.iter().zip(data).all(|(p, d)| p.selects(d))
}

#[must_use]
pub fn from_proto(elems: &[PathElem]) -> Vec<Elem> {
    elems
        .iter()
        .map(|e| Elem {
            name: e.name.clone(),
            keys: e.key.clone().into_iter().collect(),
        })
        .collect()
}

#[must_use]
pub fn to_proto(elems: &[Elem]) -> Path {
    Path {
        elem: elems
            .iter()
            .map(|e| PathElem {
                name: e.name.clone(),
                key: e.keys.clone().into_iter().collect(),
            })
            .collect(),
        ..Path::default()
    }
}

/// Parses `/interfaces/interface[name=Ethernet1/2]/state`. Inside a key
/// value `/` is ordinary text, and `\]` and `\\` are escapes.
///
/// # Errors
///
/// Returns a message when the text is not a well formed absolute path.
pub fn parse(text: &str) -> Result<Vec<Elem>, String> {
    let rest = text
        .strip_prefix('/')
        .ok_or_else(|| format!("path must start with '/': {text}"))?;
    let mut elems = Vec::new();
    let mut chars = rest.chars().peekable();
    while chars.peek().is_some() {
        let name = element_name(&mut chars);
        if name.is_empty() {
            return Err(format!("empty path element in {text}"));
        }
        let mut elem = Elem::new(&name);
        while chars.peek() == Some(&'[') {
            chars.next();
            let key = key_name(&mut chars, text)?;
            let value = key_value(&mut chars, text)?;
            if key.is_empty() {
                return Err(format!("empty key name in {text}"));
            }
            elem.keys.insert(key, value);
        }
        elems.push(elem);
        match chars.next() {
            None => {}
            Some('/') if chars.peek().is_some() => {}
            Some(_) => return Err(format!("unexpected text in {text}")),
        }
    }
    Ok(elems)
}

type Chars<'a> = std::iter::Peekable<std::str::Chars<'a>>;

/// Reads up to the next `/` or `[` and leaves it unread.
fn element_name(chars: &mut Chars<'_>) -> String {
    let mut name = String::new();
    while let Some(&c) = chars.peek() {
        if c == '/' || c == '[' {
            break;
        }
        name.push(c);
        chars.next();
    }
    name
}

/// Reads a key name and the `=` that ends it.
fn key_name(chars: &mut Chars<'_>, text: &str) -> Result<String, String> {
    let mut key = String::new();
    loop {
        match chars.next() {
            Some('=') => return Ok(key),
            Some(c) => key.push(c),
            None => return Err(format!("unterminated key in {text}")),
        }
    }
}

/// Reads a key value and the `]` that ends it.
fn key_value(chars: &mut Chars<'_>, text: &str) -> Result<String, String> {
    let mut value = String::new();
    loop {
        match chars.next() {
            Some(']') => return Ok(value),
            Some('\\') => match chars.next() {
                Some(c) => value.push(c),
                None => return Err(format!("dangling escape in {text}")),
            },
            Some(c) => value.push(c),
            None => return Err(format!("unterminated key in {text}")),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn slash_inside_a_key_is_not_a_separator() {
        let parsed = parse("/interfaces/interface[name=Ethernet1/2]/state");
        assert_eq!(
            parsed,
            Ok(vec![
                Elem::new("interfaces"),
                Elem::keyed("interface", "name", "Ethernet1/2"),
                Elem::new("state"),
            ])
        );
    }

    #[test]
    fn malformed_paths_are_refused() {
        for bad in ["interfaces", "/a//b", "/a[name=x", "/a/", "/a[=x]"] {
            assert!(parse(bad).is_err(), "{bad} was accepted");
        }
    }

    #[test]
    fn an_omitted_key_selects_every_entry() {
        let pattern = [Elem::new("interfaces"), Elem::new("interface")];
        let data = [
            Elem::new("interfaces"),
            Elem::keyed("interface", "name", "x"),
            Elem::new("state"),
        ];
        assert!(covers(&pattern, &data));
        assert!(!covers(&data, &pattern));
        // A subscription below a deleted node still concerns that node.
        assert!(overlaps(&data, &data[..2]));
    }
}
