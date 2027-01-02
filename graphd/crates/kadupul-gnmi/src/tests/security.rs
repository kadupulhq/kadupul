// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use std::os::unix::fs::symlink;

use super::support::*;
use crate::client::GnmiClient;
use crate::credentials::Credentials;
use crate::error::ErrorClass;

fn refused(reference: &str, dir: &std::path::Path) -> String {
    let error = Credentials::load(reference, dir).unwrap_err();
    assert_eq!(error.class, ErrorClass::Credentials, "{reference}");
    format!("{error} {error:?}")
}

#[test]
fn credential_paths_stay_inside_the_directory() {
    let ca = ca();
    let outside = directory(&ca.pem, "");
    let dir = directory(&ca.pem, "");
    let root = dir.path();
    let secret = outside.path().join("device.toml");

    assert!(Credentials::load("file:device.toml", root).is_ok());
    assert!(Credentials::load("file:./device.toml", root).is_ok());
    refused("device.toml", root);
    refused("env:PASSWORD", root);
    refused("file:", root);
    refused(&format!("file:{}", secret.display()), root);
    let name = outside.path().file_name().unwrap().to_str().unwrap();
    refused(&format!("file:../{name}/device.toml"), root);
    refused("file:sub/../device.toml", root);

    symlink(&secret, root.join("link.toml")).unwrap();
    refused("file:link.toml", root);
    symlink(outside.path(), root.join("linkdir")).unwrap();
    refused("file:linkdir/device.toml", root);
    // A link that stays inside is allowed.
    symlink(root.join("device.toml"), root.join("alias.toml")).unwrap();
    assert!(Credentials::load("file:alias.toml", root).is_ok());

    // The paths named inside the file follow the same rule.
    let text = std::fs::read_to_string(root.join("device.toml")).unwrap();
    symlink(outside.path().join("ca.pem"), root.join("ca-link.pem")).unwrap();
    let outside_ca = outside.path().join("ca.pem");
    for bad in ["ca-link.pem", "../ca.pem", outside_ca.to_str().unwrap()] {
        let text = text.replace("\"ca.pem\"", &format!("\"{bad}\""));
        write_private(&root.join("bad.toml"), text);
        refused("file:bad.toml", root);
    }
    for key in ["client_cert", "client_key"] {
        let extra = "client_cert = \"ca.pem\"\nclient_key = \"ca.pem\"\n".replace(
            &format!("{key} = \"ca.pem\""),
            &format!("{key} = \"ca-link.pem\""),
        );
        write_private(&root.join("bad.toml"), format!("{text}{extra}"));
        refused("file:bad.toml", root);
    }
}

#[test]
fn secrets_are_never_rendered() {
    let ca = ca();
    let dir = directory(&ca.pem, "");
    let credentials = Credentials::load("file:device.toml", dir.path()).unwrap();
    let mut rendered = format!(
        "{credentials:?} {:?} {:?}",
        credentials.username, credentials.password
    );

    // Broken files whose parser errors would quote the password.
    for text in [
        format!("password = \"{PASSWORD}\nusername = \"{USER}\""),
        format!("username = \"{USER}\"\npassword = \"{PASSWORD}\"\nca_file = 1"),
        format!("username = \"{USER}\"\npassword = \"{PASSWORD}\"\n{PASSWORD} = 1"),
    ] {
        write_private(&dir.path().join("broken.toml"), text);
        rendered.push_str(&refused("file:broken.toml", dir.path()));
    }

    let mut config = config(1, dir.path().to_owned());
    config.endpoint = format!("{USER}:{PASSWORD}@host:1");
    config.credential_ref = PASSWORD.to_owned();
    rendered.push_str(&format!("{config:?}"));
    rendered.push_str(&refused(PASSWORD, dir.path()));

    assert!(!rendered.contains(PASSWORD), "{rendered}");
    assert!(!rendered.contains(USER), "{rendered}");
}

#[test]
fn unusable_credential_files_are_refused() {
    let ca = ca();
    let dir = directory(&ca.pem, "insecure_skip_verify = true\n");
    refused("file:device.toml", dir.path());
    let dir = directory("not a certificate", "");
    refused("file:device.toml", dir.path());
    let dir = directory(&ca.pem, "client_cert = \"ca.pem\"\n");
    refused("file:device.toml", dir.path());
}

async fn connect_error(server: &TestServer, dir: &tempfile::TempDir) -> crate::error::ClientError {
    let credentials = Credentials::load("file:device.toml", dir.path()).unwrap();
    let endpoint = format!("127.0.0.1:{}", server.port);
    GnmiClient::connect(&endpoint, &credentials)
        .await
        .unwrap_err()
}

#[tokio::test(flavor = "multi_thread")]
async fn tls_is_verified_against_the_named_ca_only() {
    let trusted = ca();
    let other = ca();

    let server = serve(Some(other.leaf(false)), None, vec![]).await;
    let dir = directory(&trusted.pem, "");
    assert_eq!(connect_error(&server, &dir).await.class, ErrorClass::Tls);
    let running = start(
        config(server.port, dir.path().to_owned()),
        limits(),
        Sink::default(),
    );
    until("tls", || running.status.has(&degraded("tls"))).await;
    assert!(running.sink.calls.lock().unwrap().is_empty());

    let server = serve(Some(trusted.leaf(false)), None, vec![]).await;
    let dir = directory(&trusted.pem, "server_name = \"other.invalid\"\n");
    assert_eq!(connect_error(&server, &dir).await.class, ErrorClass::Tls);

    let server = serve(Some(trusted.leaf(true)), None, vec![]).await;
    let dir = directory(&trusted.pem, "");
    assert_eq!(connect_error(&server, &dir).await.class, ErrorClass::Tls);
}

#[tokio::test(flavor = "multi_thread")]
async fn a_plaintext_server_is_refused() {
    let server = serve(None, None, vec![]).await;
    let dir = directory(&ca().pem, "");
    let error = connect_error(&server, &dir).await;
    assert_eq!(error.class, ErrorClass::Tls, "{error}");
}

#[tokio::test(flavor = "multi_thread")]
async fn a_client_certificate_is_presented_when_configured() {
    let ca = ca();
    let (cert, key) = ca.leaf(false);
    let server = serve(Some(ca.leaf(false)), Some(ca.pem.clone()), vec![]).await;
    let dir = directory(
        &ca.pem,
        "client_cert = \"client.pem\"\nclient_key = \"client.key\"\n",
    );
    write_private(&dir.path().join("client.pem"), cert);
    write_private(&dir.path().join("client.key"), key);
    let credentials = Credentials::load("file:device.toml", dir.path()).unwrap();
    let endpoint = format!("127.0.0.1:{}", server.port);
    let mut client = GnmiClient::connect(&endpoint, &credentials).await.unwrap();
    client.capabilities().await.unwrap();

    // Without one the server refuses, at the handshake or on the first call.
    let anonymous = directory(&ca.pem, "");
    let credentials = Credentials::load("file:device.toml", anonymous.path()).unwrap();
    let timeouts = limits().timeouts;
    let error = match GnmiClient::connect_with(&endpoint, &credentials, timeouts).await {
        Ok(mut client) => client.capabilities().await.unwrap_err(),
        Err(error) => error,
    };
    // Which one depends on when the server's alert arrives: now and then the
    // channel reconnects under the call, which then runs out of time.
    assert!(
        matches!(
            error.class,
            ErrorClass::Tls | ErrorClass::Unreachable | ErrorClass::Timeout
        ),
        "{error}"
    );
}
