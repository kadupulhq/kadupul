// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! TLS material made at run time in the state directory.

use std::io::Write as _;
use std::os::unix::fs::OpenOptionsExt as _;
use std::path::Path;

use rcgen::{
    BasicConstraints, CertificateParams, DnType, ExtendedKeyUsagePurpose, IsCa, Issuer, KeyPair,
    KeyUsagePurpose,
};

/// The server certificate and key in PEM form.
pub struct ServerIdentity {
    pub certificate: String,
    pub key: String,
}

impl std::fmt::Debug for ServerIdentity {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("ServerIdentity(redacted)")
    }
}

type Error = Box<dyn std::error::Error + Send + Sync>;

/// Loads `server.pem` and `server.key`, or creates `ca.pem`, `server.pem`,
/// `server.key` and `other-ca.pem` (a CA that signed nothing, for negative
/// tests). The CA keys are never written. `sans` are added to `localhost` and
/// `127.0.0.1` when the certificate is created.
///
/// # Errors
///
/// Returns an error when a file cannot be read or written.
pub fn load_or_create(dir: &Path, sans: &[String]) -> Result<ServerIdentity, Error> {
    std::fs::create_dir_all(dir)?;
    let (certificate, key) = (dir.join("server.pem"), dir.join("server.key"));
    if dir.join("ca.pem").exists() && certificate.exists() && key.exists() {
        return Ok(ServerIdentity {
            certificate: std::fs::read_to_string(certificate)?,
            key: std::fs::read_to_string(key)?,
        });
    }

    let (ca_params, ca_key, ca_pem) = authority("Kadupul gNMI simulator CA")?;
    let (_, _, other_pem) = authority("Unrelated test CA")?;

    let mut names = vec!["localhost".to_owned(), "127.0.0.1".to_owned()];
    names.extend(sans.iter().cloned());
    let mut params = CertificateParams::new(names)?;
    params
        .distinguished_name
        .push(DnType::CommonName, "localhost");
    params.extended_key_usages = vec![ExtendedKeyUsagePurpose::ServerAuth];
    let server_key = KeyPair::generate()?;
    let signed = params.signed_by(&server_key, &Issuer::new(ca_params, ca_key))?;

    let identity = ServerIdentity {
        certificate: signed.pem(),
        key: server_key.serialize_pem(),
    };
    write(&dir.join("ca.pem"), &ca_pem, 0o644)?;
    write(&dir.join("other-ca.pem"), &other_pem, 0o644)?;
    write(&certificate, &identity.certificate, 0o644)?;
    write(&key, &identity.key, 0o600)?;
    Ok(identity)
}

fn authority(name: &str) -> Result<(CertificateParams, KeyPair, String), Error> {
    let mut params = CertificateParams::new(Vec::<String>::new())?;
    params.is_ca = IsCa::Ca(BasicConstraints::Unconstrained);
    params.distinguished_name.push(DnType::CommonName, name);
    params.key_usages = vec![KeyUsagePurpose::KeyCertSign, KeyUsagePurpose::CrlSign];
    let key = KeyPair::generate()?;
    let pem = params.self_signed(&key)?.pem();
    Ok((params, key, pem))
}

fn write(path: &Path, text: &str, mode: u32) -> std::io::Result<()> {
    let mut file = std::fs::OpenOptions::new()
        .write(true)
        .create(true)
        .truncate(true)
        .mode(mode)
        .open(path)?;
    file.write_all(text.as_bytes())
}
