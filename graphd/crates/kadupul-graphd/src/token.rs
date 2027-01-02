// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Page tokens.
//!
//! A token names where a listing stopped and what it belongs to: the method,
//! the request parameters, the principal, its grants and their policy version.
//! It is authenticated, so a token is either one this store issued or
//! malformed.

use hmac::{Hmac, Mac};
use kadupul_graph_core::ids::IdKind;
use kadupul_graph_proto::v1;
use prost::Message;
use sha2::{Digest, Sha256};
use tonic::Status;

const VERSION: u8 = 1;
const DIGEST: usize = 32;

/// What a token is bound to.
pub(crate) type Binding = [u8; DIGEST];

/// Binds a listing to its parameters, to the principal and to the principal's
/// authority. The request id differs between pages, so it is left out.
pub(crate) fn bind(
    method: &str,
    request: &impl Message,
    access: Option<&v1::AccessContext>,
) -> Binding {
    let mut access = access.cloned().unwrap_or_default();
    access.request_id.clear();
    access.grants.sort_by(|a, b| {
        (&a.scope_id, a.effect, a.inherit).cmp(&(&b.scope_id, b.effect, b.inherit))
    });
    let mut digest = Sha256::new();
    for part in [
        method.as_bytes(),
        &access.encode_to_vec(),
        &request.encode_to_vec(),
    ] {
        digest.update((part.len() as u64).to_be_bytes());
        digest.update(part);
    }
    digest.finalize().into()
}

fn mac(key: &[u8; 32]) -> Result<Hmac<Sha256>, Status> {
    Hmac::new_from_slice(key).map_err(|_| Status::internal("the page token key is unusable"))
}

pub(crate) fn issue(key: &[u8; 32], binding: &Binding, after: &str) -> Result<String, Status> {
    let mut bytes = vec![VERSION];
    bytes.extend(binding);
    bytes.extend(after.as_bytes());
    let mut mac = mac(key)?;
    mac.update(&bytes);
    bytes.extend(mac.finalize().into_bytes());
    Ok(bytes.iter().map(|b| format!("{b:02x}")).collect())
}

/// The identifier to continue after. An empty token starts at the beginning.
pub(crate) fn open(key: &[u8; 32], binding: &Binding, token: &str) -> Result<String, Status> {
    if token.is_empty() {
        return Ok(String::new());
    }
    let malformed = || Status::invalid_argument("page_token is malformed");
    let bytes = unhex(token).ok_or_else(malformed)?;
    let body = bytes.len().checked_sub(DIGEST).ok_or_else(malformed)?;
    let (body, signature) = bytes.split_at(body);
    let mut mac = mac(key)?;
    mac.update(body);
    mac.verify_slice(signature).map_err(|_| malformed())?;
    let (bound, after) = body
        .strip_prefix(&[VERSION])
        .and_then(|rest| rest.split_at_checked(DIGEST))
        .ok_or_else(malformed)?;
    if bound != binding {
        return Err(Status::failed_precondition(
            "page_token belongs to another request, caller or access policy",
        ));
    }
    let after = String::from_utf8(after.to_vec()).map_err(|_| malformed())?;
    let known = [IdKind::Resource, IdKind::Relationship, IdKind::Scope]
        .iter()
        .any(|kind| kind.is_valid(&after));
    if known { Ok(after) } else { Err(malformed()) }
}

fn unhex(text: &str) -> Option<Vec<u8>> {
    let digit = |b: u8| char::from(b).to_digit(16);
    let (pairs, rest) = text.as_bytes().as_chunks::<2>();
    if !rest.is_empty() || pairs.len() > 256 {
        return None;
    }
    pairs
        .iter()
        .map(|&[high, low]| u8::try_from(digit(high)? << 4 | digit(low)?).ok())
        .collect()
}

#[cfg(test)]
mod tests {
    use tonic::Code;

    use super::*;

    const KEY: [u8; 32] = [7; 32];
    const AFTER: &str = "kr_00000000000000000000000001";

    fn access(policy_version: u64, inherit: bool) -> v1::AccessContext {
        v1::AccessContext {
            principal: "user:1".into(),
            grants: vec![v1::ScopeGrant {
                scope_id: "s".into(),
                effect: 1,
                inherit,
            }],
            request_id: "r".into(),
            policy_version,
        }
    }

    fn binding(method: &str, kind: &str, access: &v1::AccessContext) -> Binding {
        let request = v1::ListResourcesRequest {
            r#type: kind.into(),
            ..Default::default()
        };
        bind(method, &request, Some(access))
    }

    #[test]
    fn a_token_opens_only_for_what_it_was_issued_for() -> Result<(), Status> {
        let bound = binding("List", "a", &access(1, true));
        let token = issue(&KEY, &bound, AFTER)?;
        assert_eq!(open(&KEY, &bound, &token)?, AFTER);
        let next_request = v1::AccessContext {
            request_id: "other".into(),
            ..access(1, true)
        };
        let other_principal = v1::AccessContext {
            principal: "user:2".into(),
            ..access(1, true)
        };
        assert_eq!(
            open(&KEY, &binding("List", "a", &next_request), &token)?,
            AFTER
        );

        for changed in [
            binding("List", "a", &other_principal),
            binding("List", "a", &access(2, true)),
            binding("List", "a", &access(1, false)),
            binding("List", "b", &access(1, true)),
            binding("Other", "a", &access(1, true)),
        ] {
            let code = open(&KEY, &changed, &token).map_err(|s| s.code());
            assert_eq!(code, Err(Code::FailedPrecondition));
        }
        Ok(())
    }

    #[test]
    fn a_token_that_was_not_issued_is_malformed() -> Result<(), Status> {
        let bound = binding("List", "a", &access(1, true));
        let token = issue(&KEY, &bound, AFTER)?;
        let mut flipped = token.clone();
        flipped.replace_range(4..5, if token[4..5] == *"0" { "1" } else { "0" });
        let cases = [
            "zz".into(),
            "0".into(),
            "é".into(),
            "00".repeat(40),
            token[..token.len() - 2].to_owned(),
            flipped,
            issue(&[8; 32], &bound, AFTER)?,
            issue(&KEY, &bound, "not an id")?,
            "ab".repeat(5_000),
        ];
        for bad in cases {
            let code = open(&KEY, &bound, &bad).map_err(|s| s.code());
            assert_eq!(code, Err(Code::InvalidArgument), "{bad:.40}");
        }
        Ok(())
    }
}
