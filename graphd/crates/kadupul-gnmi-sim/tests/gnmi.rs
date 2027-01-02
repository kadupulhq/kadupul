// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The simulator exercised with the generated gNMI client, over TLS.

// A failed step in a test is a failed test.
#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]

use std::time::Duration;

use kadupul_gnmi_proto::gnmi::{
    CapabilityRequest, Encoding, GetRequest, Notification, Path, PathElem, Poll, SubscribeRequest,
    SubscribeResponse, Subscription, SubscriptionList, SubscriptionMode, TypedValue,
    g_nmi_client::GNmiClient, subscribe_request::Request as SubRequest,
    subscribe_response::Response as SubResponse, subscription_list::Mode, typed_value,
};
use kadupul_gnmi_sim::path::{parse, to_proto};
use kadupul_gnmi_sim::scenario::{Emission, Scenario};
use kadupul_gnmi_sim::service::Credentials;
use kadupul_gnmi_sim::{Options, Running, control, start};
use tokio::sync::mpsc;
use tokio_stream::wrappers::ReceiverStream;
use tonic::transport::{Certificate, Channel, ClientTlsConfig};
use tonic::{Code, Request, Status, Streaming};

const SCENARIO: &str = include_str!("scenario.json");

struct Target {
    running: Running,
    dir: tempfile::TempDir,
}

async fn target_with(change: impl FnOnce(&mut Scenario)) -> Target {
    let dir = tempfile::tempdir().unwrap();
    let mut scenario = Scenario::parse(SCENARIO).unwrap();
    change(&mut scenario);
    let running = start(Options {
        scenario,
        state_dir: dir.path().to_owned(),
        credentials: Credentials {
            username: "collector".into(),
            password: "test-only".into(),
        },
        listen: "127.0.0.1:0".parse().unwrap(),
        control: dir.path().join("c.sock"),
        extra_sans: Vec::new(),
    })
    .await
    .unwrap();
    Target { running, dir }
}

async fn target() -> Target {
    target_with(|_| {}).await
}

impl Target {
    async fn channel(&self, ca: &str) -> Result<Channel, tonic::transport::Error> {
        let pem = std::fs::read(self.dir.path().join(ca)).unwrap();
        Channel::from_shared(format!("https://{}", self.running.address))
            .unwrap()
            .tls_config(
                ClientTlsConfig::new()
                    .ca_certificate(Certificate::from_pem(pem))
                    .domain_name("localhost"),
            )?
            .connect()
            .await
    }

    async fn client(&self) -> GNmiClient<Channel> {
        GNmiClient::new(self.channel("ca.pem").await.unwrap())
    }

    fn command(&self, json: &str) {
        let reply = control::apply(&self.running.sim, json);
        assert_eq!(reply["ok"], true, "{json}: {reply}");
    }
}

fn auth<T>(message: T) -> Request<T> {
    let mut request = Request::new(message);
    request
        .metadata_mut()
        .insert("username", "collector".parse().unwrap());
    request
        .metadata_mut()
        .insert("password", "test-only".parse().unwrap());
    request
}

fn path(text: &str) -> Path {
    to_proto(&parse(text).unwrap())
}

fn list(mode: Mode, encoding: Encoding, sub: SubscriptionMode) -> SubscriptionList {
    SubscriptionList {
        prefix: Some(Path {
            origin: "openconfig".into(),
            target: "sw1".into(),
            ..Path::default()
        }),
        subscription: vec![Subscription {
            path: Some(path("/interfaces/interface")),
            mode: sub.into(),
            ..Subscription::default()
        }],
        mode: mode.into(),
        encoding: encoding.into(),
        ..SubscriptionList::default()
    }
}

struct Open {
    requests: mpsc::Sender<SubscribeRequest>,
    responses: Streaming<SubscribeResponse>,
}

impl Open {
    async fn next(&mut self) -> Result<Option<SubResponse>, Status> {
        let message = tokio::time::timeout(Duration::from_secs(10), self.responses.message())
            .await
            .expect("no response in time")?;
        Ok(message.and_then(|m| m.response))
    }

    async fn update(&mut self) -> Notification {
        match self.next().await.unwrap() {
            Some(SubResponse::Update(n)) => n,
            other => panic!("expected an update, got {other:?}"),
        }
    }

    /// Updates up to `sync_response`.
    async fn synced(&mut self) -> Vec<Notification> {
        let mut all = Vec::new();
        loop {
            match self.next().await.unwrap() {
                Some(SubResponse::Update(n)) => all.push(n),
                Some(SubResponse::SyncResponse(true)) => return all,
                other => panic!("unexpected {other:?} after {all:?}"),
            }
        }
    }

    async fn quiet(&mut self) {
        let waited =
            tokio::time::timeout(Duration::from_millis(300), self.responses.message()).await;
        assert!(waited.is_err(), "unexpected message: {waited:?}");
    }
}

async fn open(target: &Target, list: SubscriptionList) -> Result<Open, Status> {
    let (requests, receiver) = mpsc::channel(4);
    requests
        .send(SubscribeRequest {
            request: Some(SubRequest::Subscribe(list)),
            extension: Vec::new(),
        })
        .await
        .unwrap();
    let responses = target
        .client()
        .await
        .subscribe(auth(ReceiverStream::new(receiver)))
        .await?
        .into_inner();
    Ok(Open {
        requests,
        responses,
    })
}

async fn stream(target: &Target) -> Open {
    open(
        target,
        list(Mode::Stream, Encoding::JsonIetf, SubscriptionMode::OnChange),
    )
    .await
    .unwrap()
}

/// Every update of the notifications as `(absolute path, value)`.
fn flatten(notifications: &[Notification]) -> Vec<(String, TypedValue)> {
    let mut out = Vec::new();
    for n in notifications {
        for update in &n.update {
            let mut text = String::new();
            for elem in elems(n.prefix.as_ref()).chain(elems(update.path.as_ref())) {
                text.push('/');
                text.push_str(&elem.name);
                for (k, v) in &elem.key {
                    text.push_str(&format!("[{k}={v}]"));
                }
            }
            out.push((text, update.val.clone().unwrap()));
        }
    }
    out
}

fn elems(path: Option<&Path>) -> impl Iterator<Item = &PathElem> {
    path.into_iter().flat_map(|p| &p.elem)
}

fn value(all: &[(String, TypedValue)], path: &str) -> typed_value::Value {
    all.iter()
        .find(|(p, _)| p == path)
        .unwrap_or_else(|| panic!("no update for {path}"))
        .1
        .value
        .clone()
        .unwrap()
}

fn ietf(value: typed_value::Value) -> serde_json::Value {
    match value {
        typed_value::Value::JsonIetfVal(bytes) => serde_json::from_slice(&bytes).unwrap(),
        other => panic!("not JSON_IETF: {other:?}"),
    }
}

const E1: &str = "/interfaces/interface[name=Ethernet1]";

#[tokio::test]
async fn capabilities_lists_models_and_encodings() {
    let t = target().await;
    let reply = t
        .client()
        .await
        .capabilities(auth(CapabilityRequest::default()))
        .await
        .unwrap()
        .into_inner();
    assert_eq!(reply.supported_models[0].name, "openconfig-interfaces");
    assert_eq!(
        reply.supported_encodings,
        vec![
            Encoding::Json as i32,
            Encoding::JsonIetf as i32,
            Encoding::Proto as i32
        ]
    );
}

#[tokio::test]
async fn wrong_or_missing_credentials_are_unauthenticated() {
    let t = target().await;
    let mut wrong = Request::new(CapabilityRequest::default());
    wrong
        .metadata_mut()
        .insert("username", "collector".parse().unwrap());
    wrong
        .metadata_mut()
        .insert("password", "wrong".parse().unwrap());
    for request in [wrong, Request::new(CapabilityRequest::default())] {
        let status = t.client().await.capabilities(request).await.unwrap_err();
        assert_eq!(status.code(), Code::Unauthenticated);
    }
    assert_eq!(t.running.sim.lock().stats.auth_failures, 2);
}

#[tokio::test]
async fn a_client_trusting_another_ca_cannot_connect() {
    let t = target().await;
    assert!(t.channel("other-ca.pem").await.is_err());
    assert!(t.channel("ca.pem").await.is_ok());
}

#[tokio::test]
async fn plaintext_is_refused() {
    let t = target().await;
    let channel = Channel::from_shared(format!("http://{}", t.running.address))
        .unwrap()
        .connect_lazy();
    let result = GNmiClient::new(channel)
        .capabilities(auth(CapabilityRequest::default()))
        .await;
    assert!(result.is_err());
}

#[tokio::test]
async fn once_ends_with_sync_echoes_the_target_and_keeps_uint64() {
    let t = target().await;
    let mut s = open(
        &t,
        list(Mode::Once, Encoding::JsonIetf, SubscriptionMode::OnChange),
    )
    .await
    .unwrap();
    let notifications = s.synced().await;
    assert_eq!(s.next().await.unwrap(), None, "ONCE closes after sync");
    for n in &notifications {
        let prefix = n.prefix.as_ref().unwrap();
        assert_eq!(
            (prefix.target.as_str(), prefix.origin.as_str()),
            ("sw1", "openconfig")
        );
        assert_eq!(n.timestamp, 1_780_315_200_000_000_000);
    }
    let all = flatten(&notifications);
    assert_eq!(
        ietf(value(&all, &format!("{E1}/state/counters/in-octets"))),
        serde_json::json!("18446744073709551615")
    );
    assert_eq!(
        ietf(value(&all, &format!("{E1}/state/mtu"))),
        serde_json::json!(9000)
    );
    assert_eq!(
        ietf(value(
            &all,
            "/interfaces/interface[name=Ethernet1/2]/state/oper-status"
        )),
        serde_json::json!("DOWN")
    );
}

#[tokio::test]
async fn proto_encoding_uses_typed_scalars() {
    let t = target().await;
    let mut s = open(
        &t,
        list(Mode::Once, Encoding::Proto, SubscriptionMode::OnChange),
    )
    .await
    .unwrap();
    let all = flatten(&s.synced().await);
    assert_eq!(
        value(&all, &format!("{E1}/state/counters/in-octets")),
        typed_value::Value::UintVal(u64::MAX)
    );
    assert_eq!(
        value(&all, &format!("{E1}/config/enabled")),
        typed_value::Value::BoolVal(true)
    );
    assert_eq!(
        value(&all, &format!("{E1}/state/oper-status")),
        typed_value::Value::StringVal("UP".into())
    );
}

#[tokio::test]
async fn no_target_in_the_request_means_none_in_the_reply() {
    let t = target().await;
    let mut request = list(Mode::Once, Encoding::JsonIetf, SubscriptionMode::OnChange);
    request.prefix = None;
    let mut s = open(&t, request).await.unwrap();
    for n in s.synced().await {
        assert_eq!(n.prefix.unwrap().target, "");
    }
}

#[tokio::test]
async fn container_emission_sends_rfc7951_subtrees() {
    let t = target_with(|s| s.emission = Emission::Container).await;
    let mut s = stream(&t).await;
    let all = flatten(&s.synced().await);
    let entry = ietf(value(&all, E1));
    assert_eq!(entry["openconfig-interfaces:name"], "Ethernet1");
    let state = &entry["openconfig-interfaces:state"];
    assert_eq!(state["oper-status"], "UP");
    assert_eq!(state["counters"]["out-octets"], "9007199254740993");

    t.command(&format!(
        r#"{{"cmd":"set","path":"{E1}/state/oper-status","value":"DOWN"}}"#
    ));
    let changed = flatten(&[s.update().await]);
    let state = ietf(value(&changed, &format!("{E1}/state")));
    assert_eq!(state["openconfig-interfaces:oper-status"], "DOWN");
    assert_eq!(state["openconfig-interfaces:ifindex"], 1);
    s.quiet().await;
}

#[tokio::test]
async fn on_change_sends_only_changes_then_explicit_deletes() {
    let t = target().await;
    let mut s = stream(&t).await;
    s.synced().await;

    t.command(&format!(
        r#"{{"cmd":"set","path":"{E1}/state/oper-status","value":"UP"}}"#
    ));
    s.quiet().await;

    t.command(&format!(
        r#"{{"cmd":"set","path":"{E1}/state/oper-status","value":"DOWN","timestamp_ns":"1780315260000000000"}}"#
    ));
    let n = s.update().await;
    assert_eq!(n.timestamp, 1_780_315_260_000_000_000);
    assert_eq!(n.update.len(), 1);

    t.command(&format!(
        r#"{{"cmd":"delete","path":"{E1}/config/description"}}"#
    ));
    let n = s.update().await;
    assert!(n.update.is_empty());
    assert_eq!(n.prefix.as_ref().unwrap().target, "sw1");
    assert_eq!(n.prefix.as_ref().unwrap().elem.len(), 2);
    assert_eq!(n.delete, vec![path("/config/description")]);

    t.command(r#"{"cmd":"delete","path":"/interfaces/interface[name=Ethernet1/2]"}"#);
    let n = s.update().await;
    assert_eq!(n.prefix.unwrap().elem, path("/interfaces").elem);
    assert_eq!(n.delete, vec![path("/interface[name=Ethernet1/2]")]);
}

#[tokio::test]
async fn rename_is_a_delete_and_an_add() {
    let t = target().await;
    let mut s = stream(&t).await;
    s.synced().await;
    t.command(r#"{"cmd":"rename_interface","from":"Ethernet1","to":"Ethernet9"}"#);
    assert_eq!(
        s.update().await.delete,
        vec![path("/interface[name=Ethernet1]")]
    );
    let added = flatten(&[s.update().await]);
    assert_eq!(
        ietf(value(&added, "/interfaces/interface[name=Ethernet9]/name")),
        "Ethernet9"
    );
    assert_eq!(
        ietf(value(
            &added,
            "/interfaces/interface[name=Ethernet9]/state/ifindex"
        )),
        1
    );
}

#[tokio::test]
async fn atomic_targets_resend_the_whole_entry() {
    let t = target_with(|s| s.atomic = true).await;
    let mut s = stream(&t).await;
    for n in s.synced().await {
        assert!(n.atomic);
    }
    t.command(&format!(
        r#"{{"cmd":"set","path":"{E1}/state/oper-status","value":"DOWN"}}"#
    ));
    let n = s.update().await;
    assert!(n.atomic);
    let all = flatten(&[n]);
    assert_eq!(
        ietf(value(&all, &format!("{E1}/config/description"))),
        "uplink"
    );
    assert_eq!(
        ietf(value(&all, &format!("{E1}/state/oper-status"))),
        "DOWN"
    );
}

#[tokio::test]
async fn poll_answers_each_poll_with_data_and_sync() {
    let t = target().await;
    let mut s = open(
        &t,
        list(Mode::Poll, Encoding::JsonIetf, SubscriptionMode::OnChange),
    )
    .await
    .unwrap();
    s.quiet().await;
    for _ in 0..2 {
        s.requests
            .send(SubscribeRequest {
                request: Some(SubRequest::Poll(Poll {})),
                extension: Vec::new(),
            })
            .await
            .unwrap();
        assert!(!s.synced().await.is_empty());
    }
}

#[tokio::test]
async fn sample_resends_and_suppress_redundant_does_not() {
    let t = target().await;
    for suppress in [false, true] {
        let mut request = list(Mode::Stream, Encoding::JsonIetf, SubscriptionMode::Sample);
        request.subscription[0].path = Some(path(
            "/interfaces/interface[name=Ethernet1]/state/oper-status",
        ));
        request.subscription[0].sample_interval = 20_000_000;
        request.subscription[0].suppress_redundant = suppress;
        let mut s = open(&t, request).await.unwrap();
        assert_eq!(s.synced().await.len(), 1);
        s.update().await;
        if suppress {
            s.quiet().await;
        } else {
            s.update().await;
        }
    }
}

#[tokio::test]
async fn updates_only_sends_sync_first() {
    let t = target().await;
    let mut request = list(Mode::Stream, Encoding::JsonIetf, SubscriptionMode::OnChange);
    request.updates_only = true;
    let mut s = open(&t, request).await.unwrap();
    assert!(s.synced().await.is_empty());
}

#[tokio::test]
async fn withheld_sync_applies_to_one_subscription_only() {
    let t = target().await;
    t.command(r#"{"cmd":"withhold_sync","entries":1}"#);
    let mut s = stream(&t).await;
    let first = flatten(&[s.update().await]);
    assert!(first.iter().all(|(p, _)| p.starts_with(E1)));
    s.quiet().await;
    let mut again = stream(&t).await;
    assert_eq!(again.synced().await.len(), 2);
}

#[tokio::test]
async fn close_after_and_drop_end_the_stream_unavailable() {
    let t = target().await;
    t.command(r#"{"cmd":"close_after","notifications":1}"#);
    let mut s = stream(&t).await;
    s.update().await;
    assert_eq!(s.next().await.unwrap_err().code(), Code::Unavailable);

    let mut s = stream(&t).await;
    s.synced().await;
    t.command(r#"{"cmd":"drop_streams"}"#);
    assert_eq!(s.next().await.unwrap_err().code(), Code::Unavailable);
}

#[tokio::test]
async fn refused_subscriptions_fail_until_switched_back() {
    let t = target().await;
    t.command(r#"{"cmd":"refuse_subscribe","refuse":true}"#);
    for _ in 0..2 {
        let refused = match open(
            &t,
            list(Mode::Stream, Encoding::JsonIetf, SubscriptionMode::OnChange),
        )
        .await
        {
            Err(status) => status,
            Ok(mut s) => s.next().await.unwrap_err(),
        };
        assert_eq!(refused.code(), Code::Unavailable);
    }
    assert_eq!(t.running.sim.lock().stats.refused, 2);
    assert_eq!(t.running.sim.lock().stats.subscribe, 0);
    t.command(r#"{"cmd":"refuse_subscribe","refuse":false}"#);
    stream(&t).await.synced().await;
}

#[tokio::test]
async fn announced_deletes_are_sent_without_the_data_existing() {
    let t = target().await;
    let mut s = stream(&t).await;
    s.synced().await;
    let leaf = "/interfaces/interface[name=Ethernet9]/config/description";
    t.command(&format!(
        r#"{{"cmd":"announce_delete","path":"{leaf}","timestamp_ns":"1780315999000000000"}}"#
    ));
    let update = s.update().await;
    assert_eq!(update.timestamp, 1_780_315_999_000_000_000);
    assert_eq!((update.delete.len(), update.update.len()), (1, 0));
    let names: Vec<&str> = elems(update.prefix.as_ref())
        .chain(elems(update.delete.first()))
        .map(|e| e.name.as_str())
        .collect();
    assert_eq!(names, ["interfaces", "interface", "config", "description"]);
    assert!(!t.running.sim.lock().leaves.keys().any(|path| {
        path.iter()
            .any(|e| e.keys.values().any(|v| v == "Ethernet9"))
    }));
}

#[tokio::test]
async fn restart_drops_streams_resets_counters_and_moves_boot_time() {
    let t = target().await;
    let mut s = stream(&t).await;
    s.synced().await;
    t.command(r#"{"cmd":"restart","boot_time_ns":"1780315300000000000"}"#);
    assert_eq!(s.next().await.unwrap_err().code(), Code::Unavailable);
    let mut s = stream(&t).await;
    let all = flatten(&s.synced().await);
    assert_eq!(
        ietf(value(&all, &format!("{E1}/state/counters/in-octets"))),
        "0"
    );
}

#[tokio::test]
async fn errors_follow_the_specification() {
    let t = target().await;
    let get = |origin: &str, text: &str, encoding: i32| {
        auth(GetRequest {
            prefix: Some(Path {
                origin: origin.into(),
                ..Path::default()
            }),
            path: vec![path(text)],
            encoding,
            ..GetRequest::default()
        })
    };
    let ietf = Encoding::JsonIetf as i32;
    let cases = [
        ("openconfig", "/bogus", ietf, Code::Unimplemented),
        (
            "openconfig",
            "/interfaces/interface[id=1]",
            ietf,
            Code::InvalidArgument,
        ),
        (
            "openconfig",
            "/interfaces/interface[name=none]",
            ietf,
            Code::NotFound,
        ),
        ("vendor", "/interfaces", ietf, Code::Unimplemented),
        (
            "openconfig",
            "/interfaces",
            Encoding::Ascii as i32,
            Code::Unimplemented,
        ),
    ];
    for (origin, text, encoding, code) in cases {
        let status = t
            .client()
            .await
            .get(get(origin, text, encoding))
            .await
            .unwrap_err();
        assert_eq!(status.code(), code, "{origin} {text}: {status}");
    }

    let mut request = list(Mode::Stream, Encoding::JsonIetf, SubscriptionMode::OnChange);
    request.subscription[0].path = Some(path("/bogus"));
    let mut s = open(&t, request).await.unwrap();
    assert_eq!(s.next().await.unwrap_err().code(), Code::Unimplemented);

    // A second subscription list on one RPC is refused.
    let mut s = stream(&t).await;
    s.synced().await;
    s.requests
        .send(SubscribeRequest {
            request: Some(SubRequest::Subscribe(list(
                Mode::Once,
                Encoding::JsonIetf,
                SubscriptionMode::OnChange,
            ))),
            extension: Vec::new(),
        })
        .await
        .unwrap();
    assert_eq!(s.next().await.unwrap_err().code(), Code::InvalidArgument);
}

#[tokio::test]
async fn get_returns_one_notification_per_path() {
    let t = target().await;
    let reply = t
        .client()
        .await
        .get(auth(GetRequest {
            prefix: Some(Path {
                target: "sw1".into(),
                ..Path::default()
            }),
            path: vec![
                path("/interfaces/interface[name=Ethernet1]/state/oper-status"),
                path("/interfaces/interface[name=Ethernet1/2]/config"),
            ],
            encoding: Encoding::JsonIetf.into(),
            ..GetRequest::default()
        }))
        .await
        .unwrap()
        .into_inner();
    assert_eq!(reply.notification.len(), 2);
    assert_eq!(reply.notification[0].prefix.as_ref().unwrap().target, "sw1");
    assert_eq!(reply.notification[0].update.len(), 1);
    assert_eq!(reply.notification[1].update.len(), 2);
}

#[tokio::test]
async fn the_control_socket_answers_line_by_line() {
    use tokio::io::{AsyncBufReadExt as _, AsyncWriteExt as _, BufReader};
    let t = target().await;
    let stream = tokio::net::UnixStream::connect(&t.running.control)
        .await
        .unwrap();
    let (read, mut write) = stream.into_split();
    let mut lines = BufReader::new(read).lines();
    write
        .write_all(b"{\"cmd\":\"stats\"}\n{\"cmd\":\"nonsense\"}\n")
        .await
        .unwrap();
    let first: serde_json::Value =
        serde_json::from_str(&lines.next_line().await.unwrap().unwrap()).unwrap();
    assert_eq!(first["ok"], true);
    assert_eq!(first["stats"]["subscribe"], 0);
    let second: serde_json::Value =
        serde_json::from_str(&lines.next_line().await.unwrap().unwrap()).unwrap();
    assert_eq!(second["ok"], false);
}

#[tokio::test]
async fn key_material_is_private_and_reused() {
    use std::os::unix::fs::PermissionsExt as _;
    let t = target().await;
    let mode = |name: &str| {
        std::fs::metadata(t.dir.path().join(name))
            .unwrap()
            .permissions()
            .mode()
            & 0o777
    };
    assert_eq!(mode("server.key"), 0o600);
    assert!(!t.dir.path().join("ca.key").exists());
    let before = std::fs::read(t.dir.path().join("ca.pem")).unwrap();
    kadupul_gnmi_sim::tls::load_or_create(t.dir.path(), &[]).unwrap();
    assert_eq!(before, std::fs::read(t.dir.path().join("ca.pem")).unwrap());
}
