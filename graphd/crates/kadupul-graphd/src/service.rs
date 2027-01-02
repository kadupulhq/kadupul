// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The gRPC services.

use std::sync::Arc;
use std::time::{Duration, Instant};

use kadupul_graph_core::access::{Access, Effect, Grant};
use kadupul_graph_core::ids::IdKind;
use kadupul_graph_core::registry::{PropertyType, Registry};
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_server::GraphAdmin;
use kadupul_graph_proto::v1::graph_read_server::GraphRead;
use kadupul_graph_proto::v1::schema_registry_server::SchemaRegistry;
use kadupul_graph_store::{
    Cancel, Page, Paged, ReadRequest, RelationshipFilter, ResourceFilter, Store, StoreError,
};
use prost::Message;
use tokio::sync::{Notify, Semaphore};
use tonic::metadata::MetadataMap;
use tonic::{Request, Response, Status};

use crate::config::Limits;
use crate::supervisor::Connectors;
use crate::token;

/// Store calls that run at once. Further calls wait within their deadline.
const MAX_CONCURRENT_CALLS: usize = 16;
/// Changes among them have places of their own, so that changes which wait for
/// the store to commit never keep a read from running.
const MAX_CONCURRENT_CHANGES: usize = 4;
/// Room for the parts of a list response that are not items.
const RESPONSE_OVERHEAD: usize = 4 << 10;

#[derive(Clone)]
pub(crate) struct GraphService(Arc<Shared>);

struct Shared {
    store: Store,
    limits: Limits,
    reads: Arc<Semaphore>,
    changes: Arc<Semaphore>,
    connectors: Connectors,
    /// Signalled after a source definition changed.
    sources_changed: Arc<Notify>,
}

/// Cancels the work when the call ends first: the deadline passed, or the
/// client went away and the handler was dropped.
struct CancelOnDrop(Cancel);

impl Drop for CancelOnDrop {
    fn drop(&mut self) {
        self.0.cancel();
    }
}

/// What the log says about a call. Labels from the caller, never content.
struct Call {
    method: &'static str,
    principal: String,
    request_id: String,
    deadline: Duration,
    min_position: u64,
    mutation: bool,
}

impl Call {
    fn read(
        method: &'static str,
        metadata: &MetadataMap,
        access: Option<&v1::AccessContext>,
        options: Option<&v1::ReadOptions>,
        limits: &Limits,
    ) -> Self {
        Self {
            method,
            principal: access.map(|a| a.principal.clone()).unwrap_or_default(),
            request_id: access.map(|a| a.request_id.clone()).unwrap_or_default(),
            deadline: deadline(metadata, limits),
            min_position: options.map_or(0, |o| o.min_position),
            mutation: false,
        }
    }

    fn admin(
        method: &'static str,
        metadata: &MetadataMap,
        actor: Option<&v1::Actor>,
        limits: &Limits,
    ) -> Self {
        Self {
            method,
            principal: actor.map(|a| a.principal.clone()).unwrap_or_default(),
            request_id: actor.map(|a| a.request_id.clone()).unwrap_or_default(),
            deadline: deadline(metadata, limits),
            min_position: 0,
            mutation: actor.is_some(),
        }
    }
}

/// The smaller of the client's timeout and the daemon's maximum.
///
/// tonic starts its own timer for the same header and answers CANCELLED when
/// it fires. Ending slightly earlier makes the answer DEADLINE_EXCEEDED, and
/// lets it reach the client while the client still waits.
fn deadline(metadata: &MetadataMap, limits: &Limits) -> Duration {
    let requested = metadata
        .get("grpc-timeout")
        .and_then(|value| value.to_str().ok())
        .and_then(parse_timeout);
    let deadline = requested.map_or(limits.max_deadline(), |t| t.min(limits.max_deadline()));
    deadline - (deadline / 10).min(Duration::from_millis(20))
}

fn late() -> Status {
    Status::deadline_exceeded("the deadline passed")
}

fn parse_timeout(text: &str) -> Option<Duration> {
    let (digits, unit) = text.split_at_checked(text.len().checked_sub(1)?)?;
    if digits.is_empty() || digits.len() > 8 || !digits.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    let amount: u64 = digits.parse().ok()?;
    match unit {
        "H" => Some(Duration::from_secs(amount * 3_600)),
        "M" => Some(Duration::from_secs(amount * 60)),
        "S" => Some(Duration::from_secs(amount)),
        "m" => Some(Duration::from_millis(amount)),
        "u" => Some(Duration::from_micros(amount)),
        "n" => Some(Duration::from_nanos(amount)),
        _ => None,
    }
}

fn status(error: StoreError) -> Status {
    match error {
        StoreError::NotFound => Status::not_found("not found"),
        StoreError::Invalid(why) => Status::invalid_argument(why),
        StoreError::Precondition(why) => Status::failed_precondition(why),
        StoreError::Conflict(why) => Status::aborted(why),
        StoreError::AlreadyExists(why) => Status::already_exists(why),
        StoreError::Exhausted(why) => Status::resource_exhausted(why),
        error @ (StoreError::Unavailable(_) | StoreError::Storage { .. }) => {
            tracing::error!(%error, "the store failed");
            Status::unavailable("the graph store is unavailable")
        }
        StoreError::Cancelled => Status::cancelled("cancelled"),
    }
}

/// Validates the caller's access. A missing context is an empty one and sees
/// nothing.
fn access(context: Option<&v1::AccessContext>) -> Result<Access, Status> {
    let mut grants = Vec::new();
    for grant in context.map(|c| c.grants.as_slice()).unwrap_or_default() {
        if !IdKind::Scope.is_valid(&grant.scope_id) {
            return Err(Status::invalid_argument("a grant names no scope id"));
        }
        let effect = match grant.effect() {
            v1::Effect::Allow => Effect::Allow,
            v1::Effect::Deny => Effect::Deny,
            v1::Effect::Unspecified => {
                return Err(Status::invalid_argument("a grant has no effect"));
            }
        };
        grants.push(Grant {
            scope_id: grant.scope_id.clone(),
            effect,
            inherit: grant.inherit,
        });
    }
    Ok(Access::new(grants))
}

fn read_request(
    context: Option<&v1::AccessContext>,
    options: Option<v1::ReadOptions>,
) -> Result<ReadRequest, Status> {
    Ok(ReadRequest {
        access: access(context)?,
        options: options.unwrap_or_default(),
    })
}

/// The position to wait for does not change what a listing contains, so a
/// later page may ask for another one.
fn without_position(options: Option<v1::ReadOptions>) -> Option<v1::ReadOptions> {
    options.map(|o| v1::ReadOptions {
        min_position: 0,
        ..o
    })
}

impl GraphService {
    pub fn new(
        store: Store,
        limits: Limits,
        connectors: Connectors,
        sources_changed: Arc<Notify>,
    ) -> Self {
        Self(Arc::new(Shared {
            store,
            limits,
            reads: Arc::new(Semaphore::new(MAX_CONCURRENT_CALLS)),
            changes: Arc::new(Semaphore::new(MAX_CONCURRENT_CHANGES)),
            connectors,
            sources_changed,
        }))
    }

    /// Runs store work on a blocking thread within the call's deadline.
    async fn run<T: Message + 'static>(
        &self,
        call: Call,
        work: impl FnOnce(&Store, &Cancel) -> Result<T, StoreError> + Send + 'static,
    ) -> Result<Response<T>, Status> {
        let started = Instant::now();
        let cancel = Cancel::default();
        let _guard = CancelOnDrop(cancel.clone());
        let outcome = tokio::time::timeout(call.deadline, self.work(&call, cancel, work))
            .await
            .unwrap_or_else(|_| Err(late()));
        // An answer that is ready when the timer is looked at wins over it,
        // however late that is.
        let outcome = if started.elapsed() > call.deadline {
            Err(late())
        } else {
            outcome
        };
        let code = outcome
            .as_ref()
            .map_or_else(Status::code, |_| tonic::Code::Ok);
        let Call {
            method,
            principal,
            request_id,
            ..
        } = call;
        let elapsed_us = u64::try_from(started.elapsed().as_micros()).unwrap_or(u64::MAX);
        if call.mutation {
            tracing::info!(
                method,
                principal,
                request_id,
                ?code,
                elapsed_us,
                "administrative call"
            );
        } else {
            tracing::debug!(method, principal, request_id, ?code, elapsed_us, "call");
        }
        outcome.map(Response::new)
    }

    async fn work<T: Message + 'static>(
        &self,
        call: &Call,
        cancel: Cancel,
        work: impl FnOnce(&Store, &Cancel) -> Result<T, StoreError> + Send + 'static,
    ) -> Result<T, Status> {
        let closed = |_| Status::unavailable("the daemon is stopping");
        let store = self.0.store.clone();
        if call.min_position > 0 {
            let mut position = store.watch_position();
            position
                .wait_for(|current| *current >= call.min_position)
                .await
                .map_err(|_| Status::unavailable("the daemon is stopping"))?;
        }
        let places = if call.mutation {
            &self.0.changes
        } else {
            &self.0.reads
        };
        let permit = places.clone().acquire_owned().await.map_err(closed)?;
        let result = tokio::task::spawn_blocking(move || {
            // Held until the thread is done, which can be later than the
            // call: cancelled work still occupies it until it notices.
            let _permit = permit;
            work(&store, &cancel)
        })
        .await
        .map_err(|_| Status::internal("the call did not finish"))?
        .map_err(status)?;
        if result.encoded_len() > self.0.limits.max_message_bytes {
            return Err(Status::resource_exhausted(
                "the answer is larger than the message limit",
            ));
        }
        Ok(result)
    }

    /// Opens the page token of a listing.
    fn page(
        &self,
        binding: &token::Binding,
        page: Option<v1::PageRequest>,
    ) -> Result<Page, Status> {
        let page = page.unwrap_or_default();
        Ok(Page {
            after: token::open(self.0.store.page_token_key(), binding, &page.page_token)?,
            size: self.0.limits.page_size(page.page_size),
            max_bytes: self.0.limits.max_message_bytes - RESPONSE_OVERHEAD,
        })
    }
}

/// The token for what follows a page; empty after the last one.
fn next_token<T>(
    store: &Store,
    binding: &token::Binding,
    paged: &Paged<T>,
) -> Result<String, StoreError> {
    paged.next.as_ref().map_or(Ok(String::new()), |after| {
        token::issue(store.page_token_key(), binding, after)
            .map_err(|e| StoreError::Unavailable(e.message().to_owned()))
    })
}

#[tonic::async_trait]
impl GraphRead for GraphService {
    async fn get_resource(
        &self,
        request: Request<v1::GetResourceRequest>,
    ) -> Result<Response<v1::GetResourceResponse>, Status> {
        let (metadata, _, request) = request.into_parts();
        let call = Call::read(
            "GetResource",
            &metadata,
            request.access.as_ref(),
            request.options.as_ref(),
            &self.0.limits,
        );
        let read = read_request(request.access.as_ref(), request.options)?;
        self.run(call, move |store, cancel| {
            store.get_resource(&read, &request.id, cancel)
        })
        .await
    }

    async fn resolve_path(
        &self,
        request: Request<v1::ResolvePathRequest>,
    ) -> Result<Response<v1::GetResourceResponse>, Status> {
        let (metadata, _, request) = request.into_parts();
        let call = Call::read(
            "ResolvePath",
            &metadata,
            request.access.as_ref(),
            request.options.as_ref(),
            &self.0.limits,
        );
        let read = read_request(request.access.as_ref(), request.options)?;
        self.run(call, move |store, cancel| {
            store.resolve_path(&read, &request.path, cancel)
        })
        .await
    }

    async fn list_resources(
        &self,
        request: Request<v1::ListResourcesRequest>,
    ) -> Result<Response<v1::ListResourcesResponse>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let context = request.access.take();
        let call = Call::read(
            "ListResources",
            &metadata,
            context.as_ref(),
            request.options.as_ref(),
            &self.0.limits,
        );
        let read = read_request(context.as_ref(), request.options)?;
        let page = request.page.take();
        request.options = without_position(request.options);
        let binding = token::bind(call.method, &request, context.as_ref());
        let page = self.page(&binding, page)?;
        let filter = ResourceFilter {
            type_name: request.r#type,
            scope_id: request.scope_id,
            include_descendant_scopes: request.include_descendant_scopes,
            parent_id: request.parent_id,
            include_inactive: request.include_inactive,
        };
        self.run(call, move |store, cancel| {
            let paged = store.list_resources(&read, &filter, &page, cancel)?;
            Ok(v1::ListResourcesResponse {
                next_page_token: next_token(store, &binding, &paged)?,
                resources: paged.items,
                metadata: Some(paged.metadata),
            })
        })
        .await
    }

    async fn list_relationships(
        &self,
        request: Request<v1::ListRelationshipsRequest>,
    ) -> Result<Response<v1::ListRelationshipsResponse>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let context = request.access.take();
        let call = Call::read(
            "ListRelationships",
            &metadata,
            context.as_ref(),
            request.options.as_ref(),
            &self.0.limits,
        );
        let read = read_request(context.as_ref(), request.options)?;
        let page = request.page.take();
        request.options = without_position(request.options);
        let binding = token::bind(call.method, &request, context.as_ref());
        let page = self.page(&binding, page)?;
        let direction = request.direction();
        let filter = RelationshipFilter {
            resource_id: request.resource_id,
            // An unset direction asks for both.
            outgoing: direction != v1::Direction::Incoming,
            incoming: direction != v1::Direction::Outgoing,
            type_name: request.r#type,
            include_inactive: request.include_inactive,
        };
        self.run(call, move |store, cancel| {
            let paged = store.list_relationships(&read, &filter, &page, cancel)?;
            Ok(v1::ListRelationshipsResponse {
                next_page_token: next_token(store, &binding, &paged)?,
                relationships: paged.items,
                metadata: Some(paged.metadata),
            })
        })
        .await
    }

    async fn get_scope(
        &self,
        request: Request<v1::GetScopeRequest>,
    ) -> Result<Response<v1::GetScopeResponse>, Status> {
        let (metadata, _, request) = request.into_parts();
        let call = Call::read(
            "GetScope",
            &metadata,
            request.access.as_ref(),
            request.options.as_ref(),
            &self.0.limits,
        );
        let read = read_request(request.access.as_ref(), request.options)?;
        self.run(call, move |store, cancel| {
            store.get_scope(&read, &request.id, cancel)
        })
        .await
    }

    async fn list_scopes(
        &self,
        request: Request<v1::ListScopesRequest>,
    ) -> Result<Response<v1::ListScopesResponse>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let context = request.access.take();
        let call = Call::read(
            "ListScopes",
            &metadata,
            context.as_ref(),
            request.options.as_ref(),
            &self.0.limits,
        );
        let read = read_request(context.as_ref(), request.options)?;
        let page = request.page.take();
        request.options = without_position(request.options);
        let binding = token::bind(call.method, &request, context.as_ref());
        let page = self.page(&binding, page)?;
        self.run(call, move |store, cancel| {
            let paged = store.list_scopes(&read, &request.parent_id, &page, cancel)?;
            Ok(v1::ListScopesResponse {
                next_page_token: next_token(store, &binding, &paged)?,
                scopes: paged.items,
                metadata: Some(paged.metadata),
            })
        })
        .await
    }
}

#[tonic::async_trait]
impl GraphAdmin for GraphService {
    async fn get_status(
        &self,
        request: Request<v1::GetStatusRequest>,
    ) -> Result<Response<v1::GetStatusResponse>, Status> {
        let call = Call::admin("GetStatus", request.metadata(), None, &self.0.limits);
        self.run(call, Store::status).await
    }

    async fn create_scope(
        &self,
        request: Request<v1::CreateScopeRequest>,
    ) -> Result<Response<v1::ScopeChange>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let actor = request.actor.get_or_insert_default();
        let call = Call::admin("CreateScope", &metadata, Some(actor), &self.0.limits);
        self.run(call, move |store, cancel| {
            store.create_scope(request, cancel)
        })
        .await
    }

    async fn move_scope(
        &self,
        request: Request<v1::MoveScopeRequest>,
    ) -> Result<Response<v1::ScopeChange>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let actor = request.actor.get_or_insert_default();
        let call = Call::admin("MoveScope", &metadata, Some(actor), &self.0.limits);
        self.run(call, move |store, cancel| store.move_scope(request, cancel))
            .await
    }

    async fn rename_scope(
        &self,
        request: Request<v1::RenameScopeRequest>,
    ) -> Result<Response<v1::ScopeChange>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let actor = request.actor.get_or_insert_default();
        let call = Call::admin("RenameScope", &metadata, Some(actor), &self.0.limits);
        self.run(call, move |store, cancel| {
            store.rename_scope(request, cancel)
        })
        .await
    }

    async fn upsert_source(
        &self,
        request: Request<v1::UpsertSourceRequest>,
    ) -> Result<Response<v1::SourceChange>, Status> {
        let (metadata, _, mut request) = request.into_parts();
        let actor = request.actor.get_or_insert_default();
        let call = Call::admin("UpsertSource", &metadata, Some(actor), &self.0.limits);
        let changed = self.0.sources_changed.clone();
        let kind = request.source.as_ref().map_or("", |s| &s.connector);
        let rules = self.0.connectors.settings(kind);
        self.run(call, move |store, cancel| {
            let change = store.upsert_source_with(request, rules, cancel)?;
            // From inside the work, so that a change whose caller stopped
            // waiting still reaches the supervisor.
            changed.notify_one();
            Ok(change)
        })
        .await
    }

    async fn list_sources(
        &self,
        request: Request<v1::ListSourcesRequest>,
    ) -> Result<Response<v1::ListSourcesResponse>, Status> {
        let call = Call::admin("ListSources", request.metadata(), None, &self.0.limits);
        self.run(call, |store, cancel| {
            Ok(v1::ListSourcesResponse {
                sources: store.sources(cancel)?,
            })
        })
        .await
    }

    async fn get_source_status(
        &self,
        request: Request<v1::GetSourceStatusRequest>,
    ) -> Result<Response<v1::SourceStatus>, Status> {
        let (metadata, _, request) = request.into_parts();
        let call = Call::admin("GetSourceStatus", &metadata, None, &self.0.limits);
        self.run(call, move |store, cancel| {
            store.source_status(&request.source, cancel)
        })
        .await
    }
}

fn property_type(property: &PropertyType) -> v1::PropertyType {
    v1::PropertyType {
        name: property.name.clone(),
        value_type: property.value_type.clone(),
        facets: property.facets.clone(),
        unit: property.unit.clone(),
        enum_values: property.enum_values.clone(),
        schema_path: property.schema_path.clone(),
        binding: property.binding.clone(),
        description: property.description.clone(),
    }
}

fn providers(registry: &Registry) -> v1::ListProvidersResponse {
    v1::ListProvidersResponse {
        providers: registry
            .providers()
            .map(|p| v1::Provider {
                namespace: p.namespace.clone(),
                title: p.title.clone(),
                current_schema_version: p.current_schema_version.clone(),
                supported_schema_versions: p.supported_schema_versions.clone(),
                upstream_reference: p.upstream_reference.clone(),
                artifact_sha256: p.artifact_sha256.clone(),
                license: p.license.clone(),
            })
            .collect(),
    }
}

fn resource_types(
    registry: &Registry,
    provider: &str,
    metadata: v1::ReadMetadata,
) -> v1::ListResourceTypesResponse {
    v1::ListResourceTypesResponse {
        resource_types: registry
            .resource_types(provider)
            .map(|t| v1::ResourceType {
                r#type: t.type_name.clone(),
                schema_version: t.schema_version.clone(),
                collection: t.collection.clone(),
                parent_type: t.parent_type.clone(),
                properties: t.properties.iter().map(property_type).collect(),
                alias_kinds: t.alias_kinds.clone(),
                description: t.description.clone(),
                deprecated: t.deprecated,
            })
            .collect(),
        read_metadata: Some(metadata),
    }
}

fn relationship_types(registry: &Registry, provider: &str) -> v1::ListRelationshipTypesResponse {
    v1::ListRelationshipTypesResponse {
        relationship_types: registry
            .relationship_types(provider)
            .map(|t| v1::RelationshipType {
                r#type: t.type_name.clone(),
                schema_version: t.schema_version.clone(),
                source_types: t.source_types.clone(),
                target_types: t.target_types.clone(),
                source_cardinality: t.source_cardinality.clone(),
                target_cardinality: t.target_cardinality.clone(),
                layer: t.layer.clone(),
                properties: t.properties.iter().map(property_type).collect(),
                description: t.description.clone(),
                deprecated: t.deprecated,
            })
            .collect(),
    }
}

/// The registry is in memory and never changes while the daemon runs, so a
/// call that returns nothing else needs neither a blocking thread nor a
/// deadline.
#[tonic::async_trait]
impl SchemaRegistry for GraphService {
    async fn list_providers(
        &self,
        _: Request<v1::ListProvidersRequest>,
    ) -> Result<Response<v1::ListProvidersResponse>, Status> {
        Ok(Response::new(providers(self.0.store.registry())))
    }

    async fn list_resource_types(
        &self,
        request: Request<v1::ListResourceTypesRequest>,
    ) -> Result<Response<v1::ListResourceTypesResponse>, Status> {
        let (metadata, _, request) = request.into_parts();
        let call = Call::read("ListResourceTypes", &metadata, None, None, &self.0.limits);
        self.run(call, move |store, cancel| {
            let metadata = store.read_metadata(cancel)?;
            Ok(resource_types(
                store.registry(),
                &request.provider,
                metadata,
            ))
        })
        .await
    }

    async fn list_relationship_types(
        &self,
        request: Request<v1::ListRelationshipTypesRequest>,
    ) -> Result<Response<v1::ListRelationshipTypesResponse>, Status> {
        let provider = &request.get_ref().provider;
        Ok(Response::new(relationship_types(
            self.0.store.registry(),
            provider,
        )))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn timeouts_are_parsed_as_the_protocol_defines_them() {
        for (text, expected) in [
            ("1H", Some(Duration::from_secs(3_600))),
            ("2M", Some(Duration::from_secs(120))),
            ("3S", Some(Duration::from_secs(3))),
            ("250m", Some(Duration::from_millis(250))),
            ("7u", Some(Duration::from_micros(7))),
            ("99999999n", Some(Duration::from_nanos(99_999_999))),
            ("", None),
            ("S", None),
            ("5", None),
            ("5x", None),
            ("-5S", None),
            ("999999999S", None),
            ("5é", None),
        ] {
            assert_eq!(parse_timeout(text), expected, "{text:?}");
        }
    }

    #[test]
    fn the_daemon_maximum_bounds_every_deadline() {
        let limits = Limits {
            max_deadline_ms: 1_000,
            ..Limits::default()
        };
        let with = |timeout: &str| {
            let mut metadata = MetadataMap::new();
            if let Ok(value) = timeout.parse() {
                metadata.insert("grpc-timeout", value);
            }
            deadline(&metadata, &limits)
        };
        assert_eq!(with("10S"), Duration::from_millis(980));
        assert_eq!(with("nonsense"), Duration::from_millis(980));
        assert_eq!(with("100m"), Duration::from_millis(90));
    }

    /// The thread that runs the daemon's tasks is held while the work ends,
    /// so the answer and the timer are both ready when it looks.
    #[tokio::test(flavor = "current_thread")]
    async fn an_answer_after_the_deadline_is_not_given() -> Result<(), Box<dyn std::error::Error>> {
        let dir = tempfile::tempdir()?;
        let registry = Arc::new(Registry::build(Vec::new())?);
        let store = Store::open(kadupul_graph_store::StoreOptions::new(dir.path()), registry)?;
        let service = GraphService::new(
            store,
            Limits::default(),
            Connectors::default(),
            Arc::new(Notify::new()),
        );
        let mut metadata = MetadataMap::new();
        metadata.insert("grpc-timeout", "100m".parse()?);
        let call = Call::read("Test", &metadata, None, None, &Limits::default());
        let hold = tokio::spawn(async {
            tokio::task::yield_now().await;
            std::thread::sleep(Duration::from_millis(300));
        });
        let answer = service
            .run(call, |_, _| {
                std::thread::sleep(Duration::from_millis(30));
                Ok(v1::ReadMetadata::default())
            })
            .await;
        hold.await?;
        let code = answer.map(|_| ()).map_err(|s| s.code());
        assert_eq!(code, Err(tonic::Code::DeadlineExceeded));
        Ok(())
    }
}
