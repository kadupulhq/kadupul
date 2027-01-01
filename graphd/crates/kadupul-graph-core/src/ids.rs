// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Opaque identifiers.
//!
//! An identifier is a kind prefix and the lowercase Crockford base32 form of
//! a 128-bit UUID version 7. The time-ordered form keeps index inserts local
//! and makes "ordered by id" a stable listing order. Nothing outside this
//! module reads meaning from the characters.

use uuid::Uuid;

const ALPHABET: &[u8; 32] = b"0123456789abcdefghjkmnpqrstvwxyz";
/// 26 characters of 5 bits hold 130 bits; the top two are always zero.
const ENCODED_LEN: usize = 26;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum IdKind {
    Resource,
    Relationship,
    Scope,
    Source,
    Observation,
}

impl IdKind {
    #[must_use]
    pub const fn prefix(self) -> &'static str {
        match self {
            Self::Resource => "kr_",
            Self::Relationship => "ke_",
            Self::Scope => "ks_",
            Self::Source => "kc_",
            Self::Observation => "ko_",
        }
    }

    /// A new identifier. Identifiers made by one process are increasing.
    #[must_use]
    pub fn generate(self) -> String {
        encode(self, Uuid::now_v7().as_u128())
    }

    /// Whether `text` has the form of an identifier of this kind. It says
    /// nothing about whether the identifier was ever assigned.
    #[must_use]
    pub fn is_valid(self, text: &str) -> bool {
        text.strip_prefix(self.prefix())
            .map(str::as_bytes)
            .is_some_and(|body| {
                body.len() == ENCODED_LEN
                    && body.iter().all(|c| ALPHABET.contains(c))
                    // A larger first character would not fit in 128 bits.
                    && body.first().is_some_and(|c| (b'0'..=b'7').contains(c))
            })
    }
}

fn encode(kind: IdKind, bits: u128) -> String {
    let mut out = String::with_capacity(3 + ENCODED_LEN);
    out.push_str(kind.prefix());
    for place in (0..ENCODED_LEN).rev() {
        let digit = (bits >> (place * 5)) & 0x1f;
        // The mask keeps the digit inside the 32-entry alphabet.
        out.push(char::from(ALPHABET[digit as usize]));
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    const KINDS: [IdKind; 5] = [
        IdKind::Resource,
        IdKind::Relationship,
        IdKind::Scope,
        IdKind::Source,
        IdKind::Observation,
    ];

    #[test]
    fn generated_ids_are_valid_only_for_their_kind() {
        for kind in KINDS {
            let id = kind.generate();
            assert_eq!(id.len(), 29);
            for other in KINDS {
                assert_eq!(other.is_valid(&id), other == kind, "{id} as {other:?}");
            }
        }
    }

    #[test]
    fn encoding_matches_known_values() {
        assert_eq!(encode(IdKind::Resource, 0), "kr_00000000000000000000000000");
        assert_eq!(
            encode(IdKind::Resource, u128::MAX),
            "kr_7zzzzzzzzzzzzzzzzzzzzzzzzz"
        );
        assert_eq!(encode(IdKind::Scope, 32), "ks_00000000000000000000000010");
    }

    #[test]
    fn ids_from_one_process_increase_and_are_unique() {
        let ids: Vec<String> = (0..10_000).map(|_| IdKind::Resource.generate()).collect();
        assert!(ids.windows(2).all(|pair| pair[0] < pair[1]));
    }

    #[test]
    fn malformed_ids_are_refused() {
        for bad in [
            "",
            "kr_",
            "kr_0000000000000000000000000",
            "kr_000000000000000000000000000",
            "kr_0000000000000000000000000l",
            "kr_0000000000000000000000000O",
            "kr_0000000000000000000000000A",
            "kr_80000000000000000000000000",
            "KR_00000000000000000000000000",
            "kr_000000000000000000000000é",
        ] {
            assert!(!IdKind::Resource.is_valid(bad), "{bad:?}");
        }
    }
}
