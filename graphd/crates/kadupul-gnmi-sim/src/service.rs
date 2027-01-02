// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The gNMI service. Behaviour follows the gNMI specification, sections 3.2,
//! 3.3 and 3.5.

use std::collections::{BTreeMap, BTreeSet};
use std::pin::Pin;
use std::sync::Arc;
use std::time::Duration;

use kadupul_gnmi_proto::gnmi::{
    CapabilityRequest, CapabilityResponse, Encoding, GetRequest, GetResponse, ModelData,
    Notification, Path, SetRequest, SetResponse, SubscribeRequest, SubscribeResponse,
    SubscriptionList, SubscriptionMode, g_nmi_server::GNmi, get_request::DataType,
    subscribe_request::Request as SubRequest, subscribe_response::Response as SubResponse,
    subscription_list::Mode,
};
use tokio::sync::mpsc;
use tokio::time::Instant;
use tokio_stream::wrappers::ReceiverStream;
use tonic::{Request, Response, Status, Streaming};

use crate::path::{Elem, covers, from_proto, overlaps, to_proto};
use crate::render::{Style, entity, notifications};
use crate::schema::{PathError, check};
use crate::sim::{
    Change, Event, Leaf, Leaves, NextSubscription, REMEMBERED_SUBSCRIPTIONS, Sim, SubscribeRecord,
    SubscribedPath,
};

/// The only origin the simulator serves; an unset origin means this one.
pub const ORIGIN: &str = "openconfig";
const GNMI_VERSION: &str = "0.10.0";
/// The shortest sample interval a client may ask for.
const MIN_SAMPLE: Duration = Duration::from_millis(10);
/// What an interval of zero, "as fast as you can", means here.
const FASTEST_SAMPLE: Duration = Duration::from_millis(100);

#[derive(Clone)]
pub struct Credentials {
    pub username: String,
    pub password: String,
}

impl std::fmt::Debug for Credentials {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Credentials(redacted)")
    }
}

#[derive(Debug, Clone)]
pub struct Target {
    pub sim: Arc<Sim>,
    pub credentials: Credentials,
}

impl Target {
    #[allow(clippy::result_large_err)]
    fn authenticate<T>(&self, request: &Request<T>) -> Result<(), Status> {
        let metadata = request.metadata();
        let value = |name: &str| metadata.get(name).and_then(|v| v.to_str().ok());
        if value("username") == Some(self.credentials.username.as_str())
            && value("password") == Some(self.credentials.password.as_str())
        {
            return Ok(());
        }
        self.sim.lock().stats.auth_failures += 1;
        Err(Status::unauthenticated("invalid username or password"))
    }

    #[allow(clippy::result_large_err)]
    fn encoding(&self, number: i32) -> Result<Encoding, Status> {
        Encoding::try_from(number)
            .ok()
            .filter(|e| {
                self.sim
                    .scenario
                    .encodings
                    .iter()
                    .any(|name| name == e.as_str_name())
            })
            .ok_or_else(|| Status::unimplemented(format!("unsupported encoding {number}")))
    }

    #[allow(clippy::result_large_err)]
    fn models(&self, used: &[ModelData]) -> Result<(), Status> {
        for model in used {
            if !self
                .sim
                .scenario
                .models
                .iter()
                .any(|m| m.name == model.name)
            {
                return Err(Status::invalid_argument(format!(
                    "unknown model {}",
                    model.name
                )));
            }
        }
        Ok(())
    }
}

/// The absolute pattern that a prefix and a path name.
#[allow(clippy::result_large_err)]
fn resolve(prefix: Option<&Path>, path: Option<&Path>) -> Result<Vec<Elem>, Status> {
    let origin_of = |p: Option<&Path>| p.map(|p| p.origin.clone()).unwrap_or_default();
    let (first, second) = (origin_of(prefix), origin_of(path));
    if !first.is_empty() && !second.is_empty() {
        return Err(Status::invalid_argument(
            "origin is set in both the prefix and the path",
        ));
    }
    let origin = if first.is_empty() { second } else { first };
    if !origin.is_empty() && origin != ORIGIN {
        return Err(Status::unimplemented(format!(
            "unsupported origin {origin}"
        )));
    }
    if path.is_some_and(|p| !p.target.is_empty()) {
        return Err(Status::invalid_argument("target is only valid in a prefix"));
    }
    let mut elems = from_proto(prefix.map_or(&[][..], |p| &p.elem));
    elems.extend(from_proto(path.map_or(&[][..], |p| &p.elem)));
    check(&elems).map_err(|e| match e {
        PathError::Invalid(m) => Status::invalid_argument(m),
        PathError::Unimplemented(m) => Status::unimplemented(m),
    })?;
    Ok(elems)
}

fn select<'a>(leaves: &'a Leaves, pattern: &[Elem]) -> Vec<(&'a [Elem], &'a Leaf)> {
    leaves
        .iter()
        .filter(|(path, _)| covers(pattern, path))
        .map(|(path, leaf)| (path.as_slice(), leaf))
        .collect()
}

type SubscribeStream =
    Pin<Box<dyn tokio_stream::Stream<Item = Result<SubscribeResponse, Status>> + Send>>;

#[tonic::async_trait]
impl GNmi for Target {
    async fn capabilities(
        &self,
        request: Request<CapabilityRequest>,
    ) -> Result<Response<CapabilityResponse>, Status> {
        self.authenticate(&request)?;
        self.sim.lock().stats.capabilities += 1;
        let scenario = &self.sim.scenario;
        Ok(Response::new(CapabilityResponse {
            supported_models: scenario
                .models
                .iter()
                .map(|m| ModelData {
                    name: m.name.clone(),
                    organization: m.organization.clone(),
                    version: m.version.clone(),
                })
                .collect(),
            supported_encodings: scenario
                .encodings
                .iter()
                .filter_map(|name| Encoding::from_str_name(name))
                .map(i32::from)
                .collect(),
            g_nmi_version: GNMI_VERSION.into(),
            extension: Vec::new(),
        }))
    }

    async fn get(&self, request: Request<GetRequest>) -> Result<Response<GetResponse>, Status> {
        self.authenticate(&request)?;
        self.sim.lock().stats.get += 1;
        let request = request.into_inner();
        let encoding = self.encoding(request.encoding)?;
        self.models(&request.use_models)?;
        let wanted = DataType::try_from(request.r#type)
            .map_err(|_| Status::invalid_argument("unknown data type"))?;
        let style = Style {
            encoding,
            emission: self.sim.scenario.emission,
            atomic: false,
            target: request
                .prefix
                .as_ref()
                .map(|p| p.target.clone())
                .unwrap_or_default(),
        };
        let paths: Vec<Option<&Path>> = if request.path.is_empty() {
            vec![None]
        } else {
            request.path.iter().map(Some).collect()
        };
        let state = self.sim.lock();
        let mut out = Vec::new();
        // Section 3.3.2: one notification for each requested path.
        for path in paths {
            let pattern = resolve(request.prefix.as_ref(), path)?;
            let mut selected = select(&state.leaves, &pattern);
            selected.retain(|(path, _)| {
                let has = |name: &str| path.iter().any(|e| e.name == name);
                match wanted {
                    DataType::All => true,
                    DataType::Config => has("config"),
                    DataType::State | DataType::Operational => has("state"),
                }
            });
            if selected.is_empty() {
                return Err(Status::not_found("no data at a requested path"));
            }
            let mut combined = Notification {
                timestamp: state.now_ns,
                prefix: Some(style.prefix(&[])),
                ..Notification::default()
            };
            for part in notifications(&selected, pattern.len(), &style, Some(state.now_ns)) {
                let prefix = from_proto(part.prefix.as_ref().map_or(&[][..], |p| &p.elem));
                for mut update in part.update {
                    let mut full = prefix.clone();
                    full.extend(from_proto(
                        update.path.as_ref().map_or(&[][..], |p| &p.elem),
                    ));
                    update.path = Some(to_proto(&full));
                    combined.update.push(update);
                }
            }
            out.push(combined);
        }
        Ok(Response::new(GetResponse {
            notification: out,
            ..GetResponse::default()
        }))
    }

    async fn set(&self, request: Request<SetRequest>) -> Result<Response<SetResponse>, Status> {
        self.authenticate(&request)?;
        self.sim.lock().stats.set += 1;
        Err(Status::unimplemented("the simulator is read-only"))
    }

    type SubscribeStream = SubscribeStream;

    async fn subscribe(
        &self,
        request: Request<Streaming<SubscribeRequest>>,
    ) -> Result<Response<Self::SubscribeStream>, Status> {
        self.authenticate(&request)?;
        {
            let mut state = self.sim.lock();
            if state.refuse_subscribe {
                state.stats.refused += 1;
                return Err(Status::unavailable(
                    "subscriptions are refused by the scenario",
                ));
            }
        }
        let inbound = request.into_inner();
        let (out, received) = mpsc::channel(64);
        let target = self.clone();
        tokio::spawn(async move {
            let next = {
                let mut state = target.sim.lock();
                state.stats.subscribe += 1;
                state.stats.active_streams += 1;
                std::mem::take(&mut state.next)
            };
            let mut stream = Stream {
                target: target.clone(),
                out: out.clone(),
                next,
                sent: 0,
            };
            if let Err(End::Status(status)) = stream.run(inbound).await {
                // The client may already be gone.
                let _ = out.send(Err(status)).await;
            }
            target.sim.lock().stats.active_streams -= 1;
        });
        Ok(Response::new(Box::pin(ReceiverStream::new(received))))
    }
}

enum End {
    /// The client went away.
    Gone,
    Status(Status),
}

impl From<Status> for End {
    fn from(status: Status) -> Self {
        Self::Status(status)
    }
}

struct Timed {
    pattern: Vec<Elem>,
    every: Duration,
    due: Instant,
    /// Sampled subscriptions that suppress unchanged values remember them.
    last: Option<BTreeMap<Vec<Elem>, serde_json::Value>>,
}

struct Stream {
    target: Target,
    out: mpsc::Sender<Result<SubscribeResponse, Status>>,
    next: NextSubscription,
    sent: u64,
}

impl Stream {
    async fn send(&self, response: SubResponse) -> Result<(), End> {
        self.out
            .send(Ok(SubscribeResponse {
                response: Some(response),
                extension: Vec::new(),
            }))
            .await
            .map_err(|_| End::Gone)
    }

    async fn notify(&mut self, all: Vec<Notification>) -> Result<(), End> {
        for notification in all {
            self.send(SubResponse::Update(notification)).await?;
            self.sent += 1;
            self.target.sim.lock().stats.notifications_sent += 1;
            if self.next.close_after.is_some_and(|n| self.sent >= n) {
                return Err(Status::unavailable("stream closed by the scenario").into());
            }
        }
        Ok(())
    }

    /// Everything the patterns select now, then `sync_response`.
    async fn snapshot(&mut self, patterns: &[Vec<Elem>], style: &Style) -> Result<(), End> {
        let limit = self.next.withhold_sync_after_entries;
        let all = {
            let state = self.target.sim.lock();
            let mut entries = BTreeSet::new();
            let mut all = Vec::new();
            for pattern in patterns {
                let mut selected = select(&state.leaves, pattern);
                if let Some(limit) = limit {
                    selected.retain(|(path, _)| {
                        entries.insert(entity(path).to_vec());
                        entries.len() <= limit
                    });
                }
                all.extend(notifications(&selected, pattern.len(), style, None));
            }
            all
        };
        self.notify(all).await?;
        if limit.is_none() {
            self.send(SubResponse::SyncResponse(true)).await?;
        }
        Ok(())
    }

    async fn run(&mut self, mut inbound: Streaming<SubscribeRequest>) -> Result<(), End> {
        let first = inbound.message().await?.ok_or(End::Gone)?;
        let Some(SubRequest::Subscribe(list)) = first.request else {
            return Err(Status::invalid_argument("no subscription exists on this RPC").into());
        };
        {
            let mut state = self.target.sim.lock();
            if state.subscriptions.len() == REMEMBERED_SUBSCRIPTIONS {
                state.subscriptions.remove(0);
            }
            state.subscriptions.push(record(&list));
        }
        let (mode, style, patterns) = self.accept(&list)?;
        let (mut events, timed) = {
            // Subscribed before the snapshot, so no change is missed. A change
            // between the two is sent again, which gNMI permits.
            let events = self.target.sim.subscribe_events();
            (events, timers(&list, &patterns)?)
        };
        {
            let stats = &mut self.target.sim.lock().stats;
            match mode {
                Mode::Once => stats.subscribe_once += 1,
                Mode::Poll => stats.subscribe_poll += 1,
                Mode::Stream => stats.subscribe_stream += 1,
            }
        }

        if mode != Mode::Poll {
            if list.updates_only {
                self.send(SubResponse::SyncResponse(true)).await?;
            } else {
                self.snapshot(&patterns, &style).await?;
            }
        }
        match mode {
            Mode::Once => Ok(()),
            Mode::Poll => loop {
                tokio::select! {
                    message = inbound.message() => {
                        match message?.and_then(|m| m.request) {
                            Some(SubRequest::Poll(_)) => {
                                self.target.sim.lock().stats.polls += 1;
                                if list.updates_only {
                                    self.send(SubResponse::SyncResponse(true)).await?;
                                } else {
                                    self.snapshot(&patterns, &style).await?;
                                }
                            }
                            Some(SubRequest::Subscribe(_)) => return Err(second_list().into()),
                            None => return Ok(()),
                        }
                    }
                    event = events.recv() => {
                        if matches!(event, Ok(Event::Drop)) {
                            return Err(dropped().into());
                        }
                    }
                }
            },
            Mode::Stream => {
                self.follow(inbound, &mut events, &list, &patterns, &style, timed)
                    .await
            }
        }
    }

    #[allow(clippy::result_large_err)]
    fn accept(&self, list: &SubscriptionList) -> Result<(Mode, Style, Vec<Vec<Elem>>), Status> {
        let mode = Mode::try_from(list.mode)
            .map_err(|_| Status::invalid_argument("unknown subscription list mode"))?;
        if list.subscription.is_empty() {
            return Err(Status::invalid_argument("the subscription list is empty"));
        }
        let encoding = self.target.encoding(list.encoding)?;
        self.target.models(&list.use_models)?;
        let patterns = list
            .subscription
            .iter()
            .map(|s| resolve(list.prefix.as_ref(), s.path.as_ref()))
            .collect::<Result<Vec<_>, _>>()?;
        let scenario = &self.target.sim.scenario;
        let style = Style {
            encoding,
            emission: scenario.emission,
            atomic: scenario.atomic,
            target: list
                .prefix
                .as_ref()
                .map(|p| p.target.clone())
                .unwrap_or_default(),
        };
        Ok((mode, style, patterns))
    }

    async fn follow(
        &mut self,
        mut inbound: Streaming<SubscribeRequest>,
        events: &mut tokio::sync::broadcast::Receiver<Event>,
        list: &SubscriptionList,
        patterns: &[Vec<Elem>],
        style: &Style,
        mut timed: Vec<Timed>,
    ) -> Result<(), End> {
        let on_change: Vec<&Vec<Elem>> = patterns
            .iter()
            .zip(&list.subscription)
            .filter(|(_, s)| s.mode() != SubscriptionMode::Sample)
            .map(|(p, _)| p)
            .collect();
        let mut listening = true;
        loop {
            let due = timed.iter().map(|t| t.due).min();
            tokio::select! {
                () = self.out.closed() => return Err(End::Gone),
                message = inbound.message(), if listening => {
                    match message? {
                        // A client that only half-closes still wants updates.
                        None => listening = false,
                        Some(_) => return Err(second_list().into()),
                    }
                }
                event = events.recv() => {
                    match event {
                        Ok(Event::Change(change)) => {
                            let all = self.changed(&change, &on_change, style);
                            self.notify(all).await?;
                        }
                        Ok(Event::Drop) => return Err(dropped().into()),
                        // Falling behind loses changes, so the client must
                        // subscribe again.
                        Err(_) => return Err(Status::resource_exhausted("client too slow").into()),
                    }
                }
                () = tokio::time::sleep_until(due.unwrap_or_else(Instant::now)), if due.is_some() => {
                    let now = Instant::now();
                    let mut all = Vec::new();
                    {
                        let state = self.target.sim.lock();
                        for timer in timed.iter_mut().filter(|t| t.due <= now) {
                            timer.due = now + timer.every;
                            let mut selected = select(&state.leaves, &timer.pattern);
                            if let Some(last) = &mut timer.last {
                                selected.retain(|(path, leaf)| {
                                    last.insert(path.to_vec(), leaf.json.clone()).as_ref()
                                        != Some(&leaf.json)
                                });
                            }
                            all.extend(notifications(
                                &selected,
                                timer.pattern.len(),
                                style,
                                Some(state.now_ns),
                            ));
                        }
                    }
                    self.notify(all).await?;
                }
            }
        }
    }

    /// The notifications one mutation causes for `ON_CHANGE` subscriptions.
    fn changed(
        &self,
        change: &Change,
        patterns: &[&Vec<Elem>],
        style: &Style,
    ) -> Vec<Notification> {
        let mut all = Vec::new();
        for deleted in &change.deletes {
            if !patterns.iter().any(|p| overlaps(p, deleted)) {
                continue;
            }
            // A deleted list entry is named below its list; anything deeper is
            // named below its entry.
            let root = entity(deleted);
            let split = if deleted.len() > root.len() {
                root.len()
            } else {
                deleted.len().saturating_sub(1)
            };
            all.push(Notification {
                timestamp: change.time_ns,
                prefix: Some(style.prefix(&deleted[..split])),
                delete: vec![to_proto(&deleted[split..])],
                ..Notification::default()
            });
        }
        for pattern in patterns {
            let sets: Vec<(&[Elem], &Leaf)> = change
                .sets
                .iter()
                .filter(|(path, _)| covers(pattern, path))
                .map(|(path, leaf)| (path.as_slice(), leaf))
                .collect();
            if sets.is_empty() {
                continue;
            }
            if !style.atomic && style.emission != crate::scenario::Emission::Container {
                all.extend(notifications(
                    &sets,
                    pattern.len(),
                    style,
                    Some(change.time_ns),
                ));
                continue;
            }
            // Container and atomic targets resend the whole enclosing node.
            let state = self.target.sim.lock();
            let mut roots: BTreeSet<&[Elem]> = sets
                .iter()
                .map(|(path, _)| {
                    if style.atomic {
                        entity(path)
                    } else {
                        &path[..path.len().saturating_sub(1).max(entity(path).len())]
                    }
                })
                .collect();
            // A node already inside another resent node is not sent twice.
            let all_roots: Vec<&[Elem]> = roots.iter().copied().collect();
            roots.retain(|root| {
                !all_roots
                    .iter()
                    .any(|outer| outer.len() < root.len() && root.starts_with(outer))
            });
            for root in roots {
                let mut selected = select(&state.leaves, root);
                selected.retain(|(path, _)| covers(pattern, path));
                all.extend(notifications(
                    &selected,
                    root.len(),
                    style,
                    Some(change.time_ns),
                ));
            }
        }
        all
    }
}

fn record(list: &SubscriptionList) -> SubscribeRecord {
    let text = |path: Option<&Path>| {
        path.map_or_else(String::new, |p| {
            p.elem
                .iter()
                .map(|e| {
                    let keys: BTreeMap<_, _> = e.key.iter().collect();
                    let keys: String = keys.iter().map(|(k, v)| format!("[{k}={v}]")).collect();
                    format!("{}{keys}", e.name)
                })
                .collect::<Vec<_>>()
                .join("/")
        })
    };
    let prefix = list.prefix.as_ref();
    SubscribeRecord {
        mode: list.mode().as_str_name().to_owned(),
        encoding: list.encoding().as_str_name().to_owned(),
        prefix_origin: prefix.map(|p| p.origin.clone()).unwrap_or_default(),
        prefix_target: prefix.map(|p| p.target.clone()).unwrap_or_default(),
        prefix_path: text(prefix),
        subscriptions: list
            .subscription
            .iter()
            .map(|s| SubscribedPath {
                origin: s
                    .path
                    .as_ref()
                    .map(|p| p.origin.clone())
                    .unwrap_or_default(),
                target: s
                    .path
                    .as_ref()
                    .map(|p| p.target.clone())
                    .unwrap_or_default(),
                path: text(s.path.as_ref()),
                mode: s.mode().as_str_name().to_owned(),
            })
            .collect(),
    }
}

#[allow(clippy::result_large_err)]
fn timers(list: &SubscriptionList, patterns: &[Vec<Elem>]) -> Result<Vec<Timed>, Status> {
    let mut timed = Vec::new();
    if list.mode() != Mode::Stream {
        return Ok(timed);
    }
    for (subscription, pattern) in list.subscription.iter().zip(patterns) {
        let mode = SubscriptionMode::try_from(subscription.mode)
            .map_err(|_| Status::invalid_argument("unknown subscription mode"))?;
        let heartbeat = Duration::from_nanos(subscription.heartbeat_interval);
        let sample = Duration::from_nanos(subscription.sample_interval);
        if mode == SubscriptionMode::TargetDefined && !sample.is_zero() {
            return Err(Status::invalid_argument(
                "sample_interval is not valid with TARGET_DEFINED",
            ));
        }
        let (every, suppress) = if mode == SubscriptionMode::Sample {
            let every = if sample.is_zero() {
                FASTEST_SAMPLE
            } else {
                sample
            };
            (every, subscription.suppress_redundant)
        } else if heartbeat.is_zero() {
            continue;
        } else {
            (heartbeat, false)
        };
        if every < MIN_SAMPLE {
            return Err(Status::invalid_argument("interval is too short"));
        }
        timed.push(Timed {
            pattern: pattern.clone(),
            every,
            due: Instant::now() + every,
            last: suppress.then(BTreeMap::new),
        });
    }
    Ok(timed)
}

fn second_list() -> Status {
    Status::invalid_argument("a subscription cannot be modified")
}

fn dropped() -> Status {
    Status::unavailable("stream dropped by the scenario")
}
