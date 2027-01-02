// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The contract over real Unix sockets, with a native gRPC client and with a
//! hand-made gRPC-Web request.

mod common;

use std::os::unix::fs::PermissionsExt;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant};

use common::*;
use http_body_util::{BodyExt, Full};
use hyper::body::Bytes;
use hyper_util::rt::TokioIo;
use kadupul_graph_core::observation::ObservationSink;
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::schema_registry_client::SchemaRegistryClient;
use kadupul_graph_store::StoreError;
use kadupul_graphd::{ConnectorContext, ConnectorFuture, Connectors, SettingRules};
use prost::Message;
use tokio::io::AsyncReadExt;
use tokio::net::UnixStream;
use tonic::{Code, Request};

fn listing(
    scope: &str,
    policy_version: u64,
    page_size: u32,
    token: &str,
) -> v1::ListResourcesRequest {
    v1::ListResourcesRequest {
        access: allow(scope, policy_version),
        r#type: INTERFACE.into(),
        page: Some(v1::PageRequest {
            page_size,
            page_token: token.into(),
        }),
        ..Default::default()
    }
}

#[tokio::test]
async fn every_service_answers_on_its_socket() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    for socket in [f.read_socket(), f.admin_socket()] {
        let mode = std::fs::metadata(&socket)?.permissions().mode();
        assert_eq!(mode & 0o777, 0o660);
    }
    let data = std::fs::metadata(&f.config.data_dir)?.permissions().mode();
    assert_eq!(data & 0o777, 0o700);

    let mut admin = f.admin().await?;
    let status = admin
        .get_status(v1::GetStatusRequest {})
        .await?
        .into_inner();
    assert!(status.ready);
    assert_eq!(status.contract_versions, ["v1"]);
    let (scope, source) = seed(&mut admin, "none").await?;
    daemon.store().apply(interfaces(&source, "b1", &[1, 2]))?;

    for socket in [f.read_socket(), f.admin_socket()] {
        let channel = channel(&socket).await?;
        let mut read = v1::graph_read_client::GraphReadClient::new(channel.clone());
        let listed = read
            .list_resources(listing(&scope, 1, 0, ""))
            .await?
            .into_inner();
        assert_eq!(listed.resources.len(), 2);
        let first = &listed.resources[0];
        let got = read
            .get_resource(v1::GetResourceRequest {
                access: allow(&scope, 1),
                id: first.id.clone(),
                ..Default::default()
            })
            .await?
            .into_inner();
        assert_eq!(got.resource.as_ref().map(|r| &r.id), Some(&first.id));
        let resolved = read
            .resolve_path(v1::ResolvePathRequest {
                access: allow(&scope, 1),
                path: first.path.clone(),
                ..Default::default()
            })
            .await?
            .into_inner();
        assert_eq!(resolved.resource.map(|r| r.id), Some(first.id.clone()));
        let related = read
            .list_relationships(v1::ListRelationshipsRequest {
                access: allow(&scope, 1),
                resource_id: first.id.clone(),
                ..Default::default()
            })
            .await?
            .into_inner();
        assert!(related.relationships.is_empty());
        let got = read
            .get_scope(v1::GetScopeRequest {
                access: allow(&scope, 1),
                id: scope.clone(),
                ..Default::default()
            })
            .await?
            .into_inner();
        assert_eq!(got.scope.map(|s| s.name), Some("lab".into()));
        let scopes = read
            .list_scopes(v1::ListScopesRequest {
                access: allow(&status.root_scope_id, 1),
                parent_id: status.root_scope_id.clone(),
                ..Default::default()
            })
            .await?
            .into_inner();
        assert_eq!(scopes.scopes.len(), 1);

        let mut schema = SchemaRegistryClient::new(channel);
        let providers = schema.list_providers(v1::ListProvidersRequest {}).await?;
        assert_eq!(providers.into_inner().providers.len(), 2);
        let types = schema
            .list_resource_types(v1::ListResourceTypesRequest {
                provider: "openconfig.interfaces".into(),
            })
            .await?
            .into_inner();
        assert_eq!(types.resource_types[0].r#type, INTERFACE);
        let metadata = types.read_metadata.ok_or("no read metadata")?;
        assert_eq!(metadata.position, daemon.store().position());
        assert!(metadata.effective_time_ns > 0 && metadata.known_at_ns > 0);
        schema
            .list_relationship_types(v1::ListRelationshipTypesRequest::default())
            .await?;
    }

    // The read socket does not have the administrative service at all.
    let mut refused = GraphAdminClient::new(channel(&f.read_socket()).await?);
    let result = refused.get_status(v1::GetStatusRequest {}).await;
    assert_eq!(
        result.map_err(|s| s.code()).err(),
        Some(Code::Unimplemented)
    );
    f.stop(daemon).await?;
    assert!(!f.read_socket().exists() && !f.admin_socket().exists());
    Ok(())
}

#[tokio::test]
async fn hidden_and_absent_answer_alike() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    let (scope, source) = seed(&mut admin, "none").await?;
    let other = admin
        .create_scope(scope_request("", "other"))
        .await?
        .into_inner();
    let other = other.scope.ok_or("no scope")?.id;
    daemon.store().apply(interfaces(&source, "b1", &[1]))?;
    let mut read = f.reader().await?;
    let id = read
        .list_resources(listing(&scope, 1, 0, ""))
        .await?
        .into_inner()
        .resources
        .remove(0)
        .id;

    let mut answers = Vec::new();
    for (access, id) in [
        (allow(&other, 1), id.clone()),
        (None, id),
        (allow(&other, 1), "kr_00000000000000000000000000".into()),
    ] {
        let request = v1::GetResourceRequest {
            access,
            id,
            ..Default::default()
        };
        let status = read.get_resource(request).await.err().ok_or("an answer")?;
        answers.push((status.code(), status.message().to_owned()));
    }
    assert_eq!(answers[0].0, Code::NotFound);
    assert!(answers.iter().all(|a| *a == answers[0]), "{answers:?}");

    let mut unclear = allow(&scope, 1);
    if let Some(access) = &mut unclear {
        access.grants[0].effect = 0;
    }
    let result = read
        .get_scope(v1::GetScopeRequest {
            access: unclear,
            id: scope,
            ..Default::default()
        })
        .await;
    assert_eq!(
        result.map_err(|s| s.code()).err(),
        Some(Code::InvalidArgument)
    );
    f.stop(daemon).await
}

#[tokio::test]
async fn unsigned_values_are_exact_over_rpc() -> TestResult {
    let values = [(1 << 53) + 1, 1 << 63, u64::MAX];
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let (scope, source) = seed(&mut f.admin().await?, "none").await?;
    daemon.store().apply(interfaces(&source, "b1", &values))?;
    let listed = f
        .reader()
        .await?
        .list_resources(listing(&scope, 1, 0, ""))
        .await?;
    let mut resources = listed.into_inner().resources;
    resources.sort_by(|a, b| a.name.cmp(&b.name));
    let read: Vec<u64> = resources
        .iter()
        .flat_map(|r| &r.properties)
        .filter_map(|p| match p.value.as_ref()?.kind.as_ref()? {
            v1::value::Kind::UintValue(v) => Some(*v),
            _ => None,
        })
        .collect();
    assert_eq!(read, values);
    f.stop(daemon).await
}

#[tokio::test]
async fn page_tokens_are_bound_to_the_request_and_the_policy() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let (scope, source) = seed(&mut f.admin().await?, "none").await?;
    daemon
        .store()
        .apply(interfaces(&source, "b1", &[1, 2, 3, 4, 5]))?;
    let mut read = f.reader().await?;

    let (mut seen, mut token, mut first) = (Vec::new(), String::new(), String::new());
    loop {
        let page = read
            .list_resources(listing(&scope, 1, 2, &token))
            .await?
            .into_inner();
        assert!(page.resources.len() <= 2);
        seen.extend(page.resources.into_iter().map(|r| r.id));
        token = page.next_page_token;
        if first.is_empty() {
            first.clone_from(&token);
        }
        if token.is_empty() {
            break;
        }
    }
    seen.sort();
    seen.dedup();
    assert_eq!(seen.len(), 5);

    // The signing key is in the store, so a token outlives the daemon.
    f.stop(daemon).await?;
    let daemon = f.start().await?;
    let mut read = f.reader().await?;
    read.list_resources(listing(&scope, 1, 2, &first)).await?;

    let other_filter = v1::ListResourcesRequest {
        include_inactive: true,
        ..listing(&scope, 1, 2, &first)
    };
    let mut other_principal = listing(&scope, 1, 2, &first);
    if let Some(access) = &mut other_principal.access {
        access.principal = "user:2".into();
    }
    for (request, expected) in [
        (other_principal, Code::FailedPrecondition),
        (listing(&scope, 2, 2, &first), Code::FailedPrecondition),
        (other_filter, Code::FailedPrecondition),
        (listing(&scope, 1, 2, "nonsense"), Code::InvalidArgument),
        (listing(&scope, 1, 2, &first[2..]), Code::InvalidArgument),
    ] {
        let result = read.list_resources(request).await;
        assert_eq!(result.map_err(|s| s.code()).err(), Some(expected));
    }
    f.stop(daemon).await
}

#[tokio::test]
async fn a_read_waits_for_its_position_within_the_deadline() -> TestResult {
    let mut f = Fixture::new()?;
    f.config.limits.max_deadline_ms = 400;
    let daemon = f.start().await?;
    let (scope, source) = seed(&mut f.admin().await?, "none").await?;
    let position = daemon.store().position();
    let mut read = f.reader().await?;
    let at = |min_position| v1::ListResourcesRequest {
        options: Some(v1::ReadOptions {
            min_position,
            ..Default::default()
        }),
        ..listing(&scope, 1, 0, "")
    };

    // With the client's timeout, and with the daemon's when there is none.
    for (timeout, bound) in [(Some(150), 380), (None, 1_000), (Some(60_000), 1_000)] {
        let mut request = Request::new(at(position + 1_000));
        if let Some(timeout) = timeout {
            request.set_timeout(Duration::from_millis(timeout));
        }
        let started = Instant::now();
        let result = read.list_resources(request).await;
        assert_eq!(
            result.map_err(|s| s.code()).err(),
            Some(Code::DeadlineExceeded)
        );
        assert!(
            started.elapsed() < Duration::from_millis(bound),
            "{timeout:?}"
        );
    }

    let waiting = tokio::spawn({
        let mut read = read.clone();
        let request = at(position + 1);
        async move { read.list_resources(request).await }
    });
    tokio::time::sleep(Duration::from_millis(50)).await;
    daemon.store().apply(interfaces(&source, "b1", &[7]))?;
    assert_eq!(waiting.await??.into_inner().resources.len(), 1);
    f.stop(daemon).await
}

#[tokio::test(flavor = "multi_thread")]
async fn work_whose_caller_is_gone_changes_nothing() -> TestResult {
    let mut f = Fixture::new()?;
    let held = Arc::new(AtomicBool::new(false));
    let hold = held.clone();
    f.options.commit_hook = Some(Arc::new(move || {
        while hold.load(Ordering::Relaxed) {
            std::thread::sleep(Duration::from_millis(5));
        }
        Ok(())
    }));
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    held.store(true, Ordering::Relaxed);
    let create = |name: &str| {
        let (mut admin, request) = (admin.clone(), scope_request("", name));
        tokio::spawn(async move { admin.create_scope(request).await })
    };
    let first = create("first");
    tokio::time::sleep(Duration::from_millis(200)).await;
    // Waits for the writer, which the first call holds.
    let abandoned = create("abandoned");
    tokio::time::sleep(Duration::from_millis(200)).await;
    abandoned.abort();
    tokio::time::sleep(Duration::from_millis(200)).await;
    held.store(false, Ordering::Relaxed);
    first.await??;
    // Serialized behind whatever the abandoned call still does.
    admin.create_scope(scope_request("", "last")).await?;

    let root = admin
        .get_status(v1::GetStatusRequest {})
        .await?
        .into_inner()
        .root_scope_id;
    let scopes = f
        .reader()
        .await?
        .list_scopes(v1::ListScopesRequest {
            access: allow(&root, 1),
            parent_id: root,
            ..Default::default()
        })
        .await?
        .into_inner()
        .scopes;
    let mut names: Vec<_> = scopes.into_iter().map(|s| s.name).collect();
    names.sort();
    assert_eq!(names, ["first", "last"]);
    f.stop(daemon).await
}

#[tokio::test]
async fn messages_over_the_limit_are_refused() -> TestResult {
    let mut f = Fixture::new()?;
    f.config.limits.max_message_bytes = 64 << 10;
    let daemon = f.start().await?;
    let mut read = f.reader().await?;
    let request = v1::ResolvePathRequest {
        path: "x".repeat(80 << 10),
        ..Default::default()
    };
    let result = read.resolve_path(request).await;
    assert_eq!(result.map_err(|s| s.code()).err(), Some(Code::OutOfRange));

    // A long listing is split into pages that fit instead of being refused.
    let (scope, source) = seed(&mut f.admin().await?, "none").await?;
    let values: Vec<u64> = (0..400).collect();
    daemon.store().apply(interfaces(&source, "b1", &values))?;
    let (mut total, mut pages, mut token) = (0, 0, String::new());
    loop {
        let page = read
            .list_resources(listing(&scope, 1, 500, &token))
            .await?
            .into_inner();
        assert!(page.encoded_len() <= 64 << 10);
        total += page.resources.len();
        pages += 1;
        token = page.next_page_token;
        if token.is_empty() {
            break;
        }
    }
    assert_eq!(total, 400);
    assert!(pages > 1);
    f.stop(daemon).await
}

#[tokio::test]
async fn a_store_failure_is_unavailable_and_a_retry_succeeds() -> TestResult {
    let mut f = Fixture::new()?;
    let failing = Arc::new(AtomicBool::new(false));
    let fail = failing.clone();
    f.options.commit_hook = Some(Arc::new(move || {
        if fail.load(Ordering::Relaxed) {
            return Err(StoreError::Unavailable("disk detail".into()));
        }
        Ok(())
    }));
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    failing.store(true, Ordering::Relaxed);
    let status = admin
        .create_scope(scope_request("", "lab"))
        .await
        .err()
        .ok_or("the call succeeded")?;
    assert_eq!(status.code(), Code::Unavailable);
    assert!(!status.message().contains("disk detail"));

    failing.store(false, Ordering::Relaxed);
    let created = admin
        .create_scope(scope_request("", "lab"))
        .await?
        .into_inner();
    let repeated = admin
        .create_scope(scope_request("", "lab"))
        .await?
        .into_inner();
    assert_eq!(created, repeated);

    let scope = created.scope.ok_or("no scope")?;
    let stale = v1::RenameScopeRequest {
        idempotency_key: "rename".into(),
        scope_id: scope.id,
        new_name: "lab2".into(),
        expected_revision: scope.revision + 1,
        ..Default::default()
    };
    let result = admin.rename_scope(stale).await;
    assert_eq!(result.map_err(|s| s.code()).err(), Some(Code::Aborted));
    f.stop(daemon).await
}

#[tokio::test]
async fn the_status_says_whether_the_store_commits() -> TestResult {
    let mut f = Fixture::new()?;
    let failing = Arc::new(AtomicBool::new(false));
    let fail = failing.clone();
    f.options.commit_hook = Some(Arc::new(move || {
        if fail.load(Ordering::Relaxed) {
            return Err(StoreError::Unavailable("disk detail".into()));
        }
        Ok(())
    }));
    let daemon = f.start().await?;
    let admin = f.admin().await?;
    let health = || {
        let mut admin = admin.clone();
        async move {
            let status = admin.get_status(v1::GetStatusRequest {}).await?;
            let status = status.into_inner();
            TestResult::Ok((status.ready, status.store_writable, status.store_error))
        }
    };
    let create = |name: &str| {
        let (mut admin, request) = (admin.clone(), scope_request("", name));
        async move { admin.create_scope(request).await.map_err(|s| s.code()) }
    };
    create("lab").await.map_err(|c| format!("{c:?}"))?;
    // A refused change says nothing about the store.
    assert_eq!(create("").await.err(), Some(Code::InvalidArgument));
    assert_eq!(health().await?, (true, true, String::new()));

    failing.store(true, Ordering::Relaxed);
    assert_eq!(create("new").await.err(), Some(Code::Unavailable));
    assert_eq!(health().await?, (true, false, "io".into()));

    failing.store(false, Ordering::Relaxed);
    create("new").await.map_err(|c| format!("{c:?}"))?;
    assert_eq!(health().await?, (true, true, String::new()));
    f.stop(daemon).await
}

#[tokio::test]
async fn a_source_has_only_the_settings_its_connector_declares() -> TestResult {
    let mut f = Fixture::new()?;
    let rules = SettingRules {
        names: &["label", "target"],
        identifying: &["target"],
    };
    let idle = |context: ConnectorContext| -> ConnectorFuture {
        Box::pin(async move { context.shutdown.cancelled().await })
    };
    f.connectors = Connectors::default()
        .with_settings("fake", rules, idle)
        .with("plain", idle);
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    let scope = admin.create_scope(scope_request("", "lab")).await?;
    let scope = scope.into_inner().scope.ok_or("no scope")?.id;
    let mut calls = 0;
    let mut upsert = |connector: &str, settings: &[(&str, &str)]| {
        calls += 1;
        let mut definition = source("src", connector, &scope, true);
        definition.settings = settings
            .iter()
            .map(|(k, v)| ((*k).to_owned(), (*v).to_owned()))
            .collect();
        let request = source_request(&calls.to_string(), definition);
        let mut admin = admin.clone();
        async move {
            let change = admin.upsert_source(request).await;
            change
                .map(|c| c.into_inner().source.unwrap_or_default().id)
                .map_err(|s| (s.code(), s.message().to_owned()))
        }
    };

    for (connector, name) in [
        ("fake", "hunter2"),
        ("fake", "Target"),
        ("fake", "community"),
        ("plain", "target"),
        ("absent", "target"),
    ] {
        let refused = upsert(connector, &[(name, "s3cret")]).await;
        let (code, message) = refused.err().ok_or("accepted")?;
        assert_eq!(code, Code::InvalidArgument, "{connector} {name}");
        assert!(!message.contains("hunter2"), "{message}");
        assert!(!message.contains("s3cret"), "{message}");
        // What looks like a name is given, so that the operator finds it.
        assert_eq!(name == "community", message.contains("community"));
    }
    let accept = |r: Result<String, (Code, String)>| r.map_err(|e| format!("{e:?}"));
    let id = accept(upsert("fake", &[("target", "sw1"), ("label", "a")]).await)?;
    // Nothing has been reported yet, so a wrong target can be corrected.
    accept(upsert("fake", &[("target", "sw2"), ("label", "a")]).await)?;
    daemon.store().apply(interfaces(&id, "b1", &[1]))?;
    accept(upsert("fake", &[("target", "sw2"), ("label", "b")]).await)?;
    for (connector, settings) in [
        ("fake", vec![("target", "sw3")]),
        ("fake", vec![]),
        ("plain", vec![]),
    ] {
        let refused = upsert(connector, &settings).await;
        let (code, message) = refused.err().ok_or("accepted")?;
        assert_eq!(code, Code::FailedPrecondition, "{message}");
        assert!(message.contains("has reported resources"), "{message}");
        assert!(!message.contains("sw3"), "{message}");
        assert_eq!(connector == "fake", message.contains("target"));
    }
    f.stop(daemon).await
}

#[tokio::test]
async fn a_connection_over_the_limit_is_closed() -> TestResult {
    let mut f = Fixture::new()?;
    f.config.limits.max_connections = 2;
    let daemon = f.start().await?;
    let closes = async |stream: &mut UnixStream| {
        let mut byte = [0; 1];
        let read = tokio::time::timeout(Duration::from_millis(300), stream.read(&mut byte));
        read.await.is_ok_and(|r| !matches!(r, Ok(n) if n > 0))
    };
    let mut first = UnixStream::connect(f.read_socket()).await?;
    let mut second = UnixStream::connect(f.read_socket()).await?;
    assert!(!closes(&mut first).await && !closes(&mut second).await);
    let mut third = UnixStream::connect(f.read_socket()).await?;
    assert!(closes(&mut third).await);
    // The other socket has places of its own.
    let admin = f.admin().await?.get_status(v1::GetStatusRequest {}).await?;
    assert!(admin.into_inner().ready);
    // A place is free again when its connection ends.
    drop(first);
    eventually("a free place", || async {
        let mut read = match f.reader().await {
            Ok(read) => read,
            Err(_) => return Ok(false),
        };
        let request = v1::GetScopeRequest {
            access: allow("", 1),
            ..Default::default()
        };
        let code = read.get_scope(request).await.err().map(|s| s.code());
        Ok(code.is_some_and(|c| c != Code::Unavailable && c != Code::Unknown))
    })
    .await?;
    drop(second);
    f.stop(daemon).await
}

#[tokio::test]
async fn a_directory_that_is_too_open_stops_the_start() -> TestResult {
    let mut f = Fixture::new()?;
    let (data, run) = (f.config.data_dir.clone(), f.config.runtime_dir.clone());
    let daemon = f.start().await?;
    f.stop(daemon).await?;
    let mode = std::fs::metadata(&run)?.permissions().mode();
    assert_eq!(mode & 0o777, 0o750);

    for (dir, mode, key, who, fixed) in [
        (&data, 0o750, "data_dir", "its group", "0700"),
        (&data, 0o701, "data_dir", "others", "0700"),
        (&data, 0o755, "data_dir", "its group and others", "0700"),
        (&run, 0o755, "runtime_dir", "others", "0750"),
        (&run, 0o771, "runtime_dir", "others", "0770"),
    ] {
        let before = std::fs::metadata(dir)?.permissions();
        std::fs::set_permissions(dir, std::fs::Permissions::from_mode(mode))?;
        let error = f.start().await.err().ok_or("the daemon started")?;
        let error = error.to_string();
        let path = dir.display().to_string();
        let found = format!("{mode:04o}");
        for part in [key, who, &path, &found, &format!("chmod {fixed}")] {
            assert!(error.contains(part), "{part} is not in: {error}");
        }
        std::fs::set_permissions(dir, before)?;
    }
    let daemon = f.start().await?;
    f.stop(daemon).await
}

#[tokio::test]
async fn a_peer_that_is_not_listed_gets_no_answer() -> TestResult {
    use std::os::unix::fs::MetadataExt;
    let mut f = Fixture::new()?;
    let own = std::fs::metadata(f.dir.path())?.uid();
    f.config.read_uids = vec![own + 1];
    f.config.admin_uids = vec![own + 1, own];
    let daemon = f.start().await?;
    let mut stream = UnixStream::connect(f.read_socket()).await?;
    let mut answer = Vec::new();
    let read = tokio::time::timeout(Duration::from_secs(5), stream.read_to_end(&mut answer));
    // Closed by the daemon, as an end of file or as a reset.
    let _ = read.await?;
    assert!(answer.is_empty());
    f.admin().await?.get_status(v1::GetStatusRequest {}).await?;
    f.stop(daemon).await
}

#[tokio::test]
async fn grpc_web_over_http_1_works_on_the_socket() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    for (socket, expected) in [(f.admin_socket(), "0"), (f.read_socket(), "12")] {
        let stream = UnixStream::connect(&socket).await?;
        let (mut sender, connection) =
            hyper::client::conn::http1::handshake(TokioIo::new(stream)).await?;
        tokio::spawn(connection);
        let request = http::Request::post("/kadupul.graph.v1.GraphAdmin/GetStatus")
            .header("host", "localhost")
            .header("content-type", "application/grpc-web+proto")
            .header("x-grpc-web", "1")
            .header("grpc-timeout", "10S")
            .body(Full::new(Bytes::from_static(&[0; 5])))?;
        let response = sender.send_request(request).await?;
        assert_eq!(response.status(), 200);
        assert_eq!(
            response.headers()["content-type"],
            "application/grpc-web+proto"
        );
        let header = response.headers().get("grpc-status").cloned();
        let body = response.into_body().collect().await?.to_bytes();

        let (mut rest, mut message, mut status) = (&body[..], None, String::new());
        while let Some((head, tail)) = rest.split_at_checked(5) {
            let length = u32::from_be_bytes(head[1..].try_into()?) as usize;
            let (frame, tail) = tail.split_at_checked(length).ok_or("a short frame")?;
            if head[0] & 0x80 == 0 {
                message = Some(v1::GetStatusResponse::decode(frame)?);
            } else {
                status = std::str::from_utf8(frame)?
                    .lines()
                    .find_map(|l| l.strip_prefix("grpc-status:"))
                    .unwrap_or_default()
                    .trim()
                    .to_owned();
            }
            rest = tail;
        }
        if let Some(header) = header {
            status = header.to_str()?.to_owned();
        }
        assert_eq!(status, expected);
        assert_eq!(message.map(|m| m.ready), (expected == "0").then_some(true));
    }
    f.stop(daemon).await
}

#[tokio::test]
async fn one_daemon_owns_its_directories() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let shutdown = f.shutdown.clone();
    let second = f.start().await.err().ok_or("a second daemon started")?;
    assert!(second.to_string().contains("another kadupul-graphd"));
    // The refused one must not have taken the sockets away.
    f.admin().await?.get_status(v1::GetStatusRequest {}).await?;
    shutdown.cancel();
    daemon.wait().await?;

    // Something that is not a socket is never replaced.
    std::fs::write(f.read_socket(), "precious")?;
    assert!(f.start().await.is_err());
    assert_eq!(std::fs::read_to_string(f.read_socket())?, "precious");
    Ok(())
}

#[tokio::test]
async fn a_list_filter_answers_alike_for_hidden_and_absent() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    let (hidden_scope, source) = seed(&mut admin, "none").await?;
    let own = admin.create_scope(scope_request("", "own")).await?;
    let own = own.into_inner().scope.ok_or("no scope")?.id;
    daemon.store().apply(interfaces(&source, "b1", &[1]))?;
    let mut read = f.reader().await?;
    let listed = read
        .list_resources(listing(&hidden_scope, 1, 0, ""))
        .await?;
    let hidden = listed.into_inner().resources.remove(0);
    // The parent has a child, so an unfiltered answer would not be empty.
    let options = Some(v1::ReadOptions {
        // The answer repeats the time of the read, which must not differ.
        effective_time_ns: 1_000,
        ..Default::default()
    });

    let mut scopes = Vec::new();
    for id in [&hidden_scope, "ks_00000000000000000000000000"] {
        let by_scope = v1::ListResourcesRequest {
            access: allow(&own, 1),
            options,
            scope_id: id.to_owned(),
            include_descendant_scopes: true,
            include_inactive: true,
            ..Default::default()
        };
        let children = v1::ListScopesRequest {
            access: allow(&own, 1),
            options,
            parent_id: id.to_owned(),
            ..Default::default()
        };
        scopes.push((
            read.list_resources(by_scope).await?.into_inner(),
            read.list_scopes(children).await?.into_inner(),
        ));
    }
    assert!(scopes[0].0.resources.is_empty() && scopes[0].1.scopes.is_empty());
    assert_eq!(scopes[0], scopes[1]);

    let mut resources = Vec::new();
    for id in [&hidden.parent_id, "kr_00000000000000000000000000"] {
        let by_parent = v1::ListResourcesRequest {
            access: allow(&own, 1),
            options,
            parent_id: id.to_owned(),
            include_inactive: true,
            ..Default::default()
        };
        let edges = v1::ListRelationshipsRequest {
            access: allow(&own, 1),
            options,
            resource_id: id.to_owned(),
            include_inactive: true,
            ..Default::default()
        };
        resources.push((
            read.list_resources(by_parent).await?.into_inner(),
            read.list_relationships(edges).await?.into_inner(),
        ));
    }
    let (children, edges) = &resources[0];
    assert!(children.resources.is_empty() && edges.relationships.is_empty());
    for metadata in [&children.metadata, &edges.metadata] {
        assert_eq!(metadata.as_ref().map(|m| m.warnings.len()), Some(0));
    }
    assert_eq!(resources[0], resources[1]);
    f.stop(daemon).await
}

#[tokio::test]
async fn a_guessed_name_of_a_hidden_ancestor_is_not_confirmed() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    let status = admin.get_status(v1::GetStatusRequest {}).await?;
    let root = status.into_inner().root_scope_id;
    let acme = admin.create_scope(scope_request("", "acme")).await?;
    let acme = acme.into_inner().scope.ok_or("no scope")?.id;
    let lab = admin.create_scope(scope_request(&acme, "lab")).await?;
    let lab = lab.into_inner().scope.ok_or("no scope")?.id;
    let request = source_request("source", source("src", "none", &lab, true));
    let source = admin.upsert_source(request).await?.into_inner().source;
    let source = source.ok_or("no source")?.id;
    daemon.store().apply(interfaces(&source, "b1", &[1]))?;
    let read = f.reader().await?;
    let resolve = |scope: &str, path: String| {
        let (mut read, access) = (read.clone(), allow(scope, 1));
        async move {
            let request = v1::ResolvePathRequest {
                access,
                path,
                ..Default::default()
            };
            read.resolve_path(request).await
        }
    };

    let mut refusals = Vec::new();
    for name in ["acme", &acme, "nosuch", "ks_00000000000000000000000000"] {
        let got = resolve(&lab, format!("{name}/lab:nodes/sw1")).await;
        let status = got.err().ok_or("the path resolved")?;
        let mut headers = status.metadata().clone().into_headers();
        // The clock may move between the two calls.
        headers.remove("date");
        let details = status.details().to_vec();
        refusals.push((status.code(), status.message().to_owned(), details, headers));
    }
    assert_eq!(refusals[0].0, Code::NotFound);
    assert!(refusals.iter().all(|r| *r == refusals[0]), "{refusals:?}");

    // The path starts at what this caller sees.
    let path = "lab:nodes/sw1".to_owned();
    let found = resolve(&lab, path.clone()).await?.into_inner();
    let found = found.resource.ok_or("no resource")?;
    assert_eq!(found.path, path);
    let named = resolve(&root, "acme/lab:nodes/sw1".into()).await?;
    assert_eq!(named.into_inner().resource.map(|r| r.id), Some(found.id));
    f.stop(daemon).await
}
