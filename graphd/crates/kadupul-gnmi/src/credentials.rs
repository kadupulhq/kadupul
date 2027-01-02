// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Credential files. Every path is resolved, symlinks included, and must stay
//! inside the credentials directory. A file is opened one component at a time
//! without following links, and its type and mode are checked on the open
//! descriptor before anything is read.

use std::fmt;
use std::fs::File;
use std::io::Read;
use std::os::unix::fs::PermissionsExt;
use std::path::{Component, Path, PathBuf};

use rustix::fs::{Mode, OFlags};
use rustls::pki_types::CertificateDer;
use rustls::pki_types::pem::PemObject;
use serde::Deserialize;

use crate::error::{ClientError, ErrorClass};

/// Far above any real credential or CA bundle; stops a wrong path from being
/// read into memory.
const MAX_FILE_BYTES: u64 = 1 << 20;

/// A value that is never printed.
#[derive(Clone, Deserialize)]
#[serde(transparent)]
pub struct Secret(String);

impl Secret {
    pub(crate) fn expose(&self) -> &str {
        &self.0
    }
}

impl fmt::Debug for Secret {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("[redacted]")
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct CredentialFile {
    username: Secret,
    password: Secret,
    ca_file: String,
    server_name: Option<String>,
    client_cert: Option<String>,
    client_key: Option<String>,
}

/// A loaded credential.
#[derive(Clone)]
pub struct Credentials {
    pub(crate) username: Secret,
    pub(crate) password: Secret,
    pub(crate) ca_pem: Vec<u8>,
    pub(crate) server_name: Option<String>,
    /// Certificate and key for mutual TLS.
    pub(crate) identity: Option<(Vec<u8>, Secret)>,
}

impl fmt::Debug for Credentials {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Credentials([redacted])")
    }
}

const fn refused(detail: &'static str) -> ClientError {
    ClientError::new(ErrorClass::Credentials, detail)
}

impl Credentials {
    /// Reads `file:<relative path>` under `directory`. Blocks on file I/O.
    pub fn load(credential_ref: &str, directory: &Path) -> Result<Self, ClientError> {
        let relative = credential_ref
            .strip_prefix("file:")
            .ok_or_else(|| refused("credential_ref must have the form file:<relative path>"))?;
        let root = directory
            .canonicalize()
            .map_err(|_| refused("credentials directory cannot be opened"))?;
        let bytes = read_contained(&root, relative)?;
        let text = String::from_utf8(bytes).map_err(|_| refused("credential file is not UTF-8"))?;
        // The TOML error quotes the offending line, so it is dropped.
        let file: CredentialFile =
            toml::from_str(&text).map_err(|_| refused("credential file is not valid"))?;

        let ca_pem = read_contained(&root, &file.ca_file)?;
        let mut certificates = CertificateDer::pem_slice_iter(&ca_pem).peekable();
        if certificates.peek().is_none() || certificates.any(|c| c.is_err()) {
            return Err(refused("ca_file holds no usable PEM certificate"));
        }
        let identity = match (file.client_cert, file.client_key) {
            (None, None) => None,
            (Some(cert), Some(key)) => {
                let key = String::from_utf8(read_contained(&root, &key)?)
                    .map_err(|_| refused("client_key is not PEM"))?;
                Some((read_contained(&root, &cert)?, Secret(key)))
            }
            _ => return Err(refused("client_cert and client_key must be set together")),
        };
        Ok(Self {
            username: file.username,
            password: file.password,
            ca_pem,
            server_name: file.server_name,
            identity,
        })
    }
}

fn read_contained(root: &Path, relative: &str) -> Result<Vec<u8>, ClientError> {
    let relative = Path::new(relative);
    let plain = relative
        .components()
        .all(|c| matches!(c, Component::Normal(_) | Component::CurDir));
    if !plain || relative.as_os_str().is_empty() {
        return Err(refused("credential paths must be relative and without .."));
    }
    let resolved: PathBuf = root
        .join(relative)
        .canonicalize()
        .map_err(|_| refused("credential file cannot be opened"))?;
    if !resolved.starts_with(root) {
        return Err(refused("credential path leaves the credentials directory"));
    }
    let beneath = resolved
        .strip_prefix(root)
        .map_err(|_| refused("credential path leaves the credentials directory"))?;
    let file = open_beneath(root, beneath)?;
    let metadata = file
        .metadata()
        .map_err(|_| refused("credential file cannot be opened"))?;
    if !metadata.is_file() || metadata.len() > MAX_FILE_BYTES {
        return Err(refused("credential path is not a small regular file"));
    }
    // Write access would let another user choose the CA.
    if metadata.permissions().mode() & 0o077 != 0 {
        return Err(refused("credential file is accessible to group or others"));
    }
    let mut bytes = Vec::new();
    file.take(MAX_FILE_BYTES)
        .read_to_end(&mut bytes)
        .map_err(|_| refused("credential file cannot be read"))?;
    Ok(bytes)
}

/// Opens `relative`, which has no links, one component at a time. A component
/// replaced by a link after it was resolved is refused instead of followed, so
/// the open file is inside `root`.
pub(crate) fn open_beneath(root: &Path, relative: &Path) -> Result<File, ClientError> {
    let failed = |_| refused("credential file cannot be opened");
    let flags = OFlags::RDONLY | OFlags::NOFOLLOW | OFlags::CLOEXEC;
    let mut fd =
        rustix::fs::open(root, flags | OFlags::DIRECTORY, Mode::empty()).map_err(failed)?;
    let mut components = relative.components().peekable();
    while let Some(component) = components.next() {
        let Component::Normal(name) = component else {
            return Err(refused("credential path is not a plain path"));
        };
        // NONBLOCK: opening a FIFO must not wait for a writer.
        let kind = if components.peek().is_some() {
            OFlags::DIRECTORY
        } else {
            OFlags::NONBLOCK
        };
        fd = rustix::fs::openat(&fd, name, flags | kind, Mode::empty()).map_err(failed)?;
    }
    Ok(File::from(fd))
}
