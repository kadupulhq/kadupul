// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The gNMI client: Capabilities, Get and Subscribe over verified TLS.

use std::fmt;
use std::time::Duration;

use kadupul_gnmi_proto::gnmi;
use kadupul_gnmi_proto::gnmi::g_nmi_client::GNmiClient as Generated;
use tokio_stream::StreamExt;
use tonic::codegen::http::uri::Authority;
use tonic::metadata::{Ascii, MetadataValue};
use tonic::transport::{Certificate, Channel, ClientTlsConfig, Endpoint, Identity};
use tonic::{Request, Streaming};

use crate::credentials::Credentials;
use crate::error::{ClientError, ErrorClass};

/// The responses of one Subscribe call.
pub type SubscribeStream = Streaming<gnmi::SubscribeResponse>;

#[derive(Debug, Clone, Copy)]
pub(crate) struct Timeouts {
    pub connect: Duration,
    pub rpc: Duration,
    /// HTTP/2 ping interval. gRPC servers by default drop a client that pings
    /// a quiet stream more often than every five minutes.
    pub keepalive: Duration,
    pub max_message_bytes: usize,
}

impl Default for Timeouts {
    fn default() -> Self {
        Self {
            connect: Duration::from_secs(10),
            rpc: Duration::from_secs(30),
            keepalive: Duration::from_secs(310),
            max_message_bytes: 16 * 1024 * 1024,
        }
    }
}

/// What a target advertises. Advertised is not verified.
#[derive(Debug, Clone, Default)]
pub struct Capabilities {
    pub models: Vec<gnmi::ModelData>,
    pub encodings: Vec<gnmi::Encoding>,
    pub gnmi_version: String,
}

/// A connected read-only client.
#[derive(Clone)]
pub struct GnmiClient {
    inner: Generated<Channel>,
    username: MetadataValue<Ascii>,
    password: MetadataValue<Ascii>,
    rpc_timeout: Duration,
}

impl fmt::Debug for GnmiClient {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("GnmiClient").finish_non_exhaustive()
    }
}

fn header(value: &str) -> Result<MetadataValue<Ascii>, ClientError> {
    let mut value: MetadataValue<Ascii> = value.parse().map_err(|_| {
        ClientError::new(
            ErrorClass::Credentials,
            "username or password cannot be sent as gRPC metadata",
        )
    })?;
    value.set_sensitive(true);
    Ok(value)
}

impl GnmiClient {
    /// Connects to `host:port`, verifying the server against the credential's
    /// CA and nothing else.
    pub async fn connect(endpoint: &str, credentials: &Credentials) -> Result<Self, ClientError> {
        Self::connect_with(endpoint, credentials, Timeouts::default()).await
    }

    pub(crate) async fn connect_with(
        endpoint: &str,
        credentials: &Credentials,
        timeouts: Timeouts,
    ) -> Result<Self, ClientError> {
        let invalid = ClientError::new(ErrorClass::Unreachable, "endpoint is not host:port");
        let authority: Authority = endpoint.parse().map_err(|_| invalid.clone())?;
        if endpoint.contains('@') || authority.port_u16().is_none() {
            return Err(invalid);
        }
        let username = header(credentials.username.expose())?;
        let password = header(credentials.password.expose())?;

        let mut tls =
            ClientTlsConfig::new().ca_certificate(Certificate::from_pem(&credentials.ca_pem));
        if let Some(name) = &credentials.server_name {
            tls = tls.domain_name(name.clone());
        }
        if let Some((cert, key)) = &credentials.identity {
            tls = tls.identity(Identity::from_pem(cert, key.expose()));
        }
        // The scheme is fixed here; there is no plaintext variant to select.
        let endpoint = Endpoint::from_shared(format!("https://{authority}"))
            .map_err(|_| invalid)?
            .tls_config(tls)
            .map_err(|_| ClientError::new(ErrorClass::Tls, "TLS settings are not usable"))?
            .connect_timeout(timeouts.connect)
            .tcp_keepalive(Some(Duration::from_secs(60)))
            .http2_keep_alive_interval(timeouts.keepalive)
            .keep_alive_timeout(Duration::from_secs(20));

        let channel = tokio::time::timeout(timeouts.connect, endpoint.connect())
            .await
            .map_err(|_| ClientError::new(ErrorClass::Timeout, "connect timed out"))?
            .map_err(|error| ClientError::from_connect(&error))?;
        Ok(Self {
            inner: Generated::new(channel).max_decoding_message_size(timeouts.max_message_bytes),
            username,
            password,
            rpc_timeout: timeouts.rpc,
        })
    }

    fn request<T>(&self, message: T) -> Request<T> {
        let mut request = Request::new(message);
        let metadata = request.metadata_mut();
        metadata.insert("username", self.username.clone());
        metadata.insert("password", self.password.clone());
        request
    }

    pub async fn capabilities(&mut self) -> Result<Capabilities, ClientError> {
        let request = self.request(gnmi::CapabilityRequest::default());
        let response = timed(self.rpc_timeout, self.inner.capabilities(request)).await?;
        let response = response.into_inner();
        Ok(Capabilities {
            encodings: response
                .supported_encodings
                .iter()
                .filter_map(|e| gnmi::Encoding::try_from(*e).ok())
                .collect(),
            models: response.supported_models,
            // The generator keeps the proto's unusual capitalisation.
            gnmi_version: response.g_nmi_version,
        })
    }

    pub async fn get(
        &mut self,
        message: gnmi::GetRequest,
    ) -> Result<gnmi::GetResponse, ClientError> {
        let request = self.request(message);
        let response = timed(self.rpc_timeout, self.inner.get(request)).await?;
        Ok(response.into_inner())
    }

    /// Opens a subscription. The request side stays open until the returned
    /// stream is dropped, which cancels the RPC.
    pub async fn subscribe(
        &mut self,
        subscriptions: gnmi::SubscriptionList,
    ) -> Result<SubscribeStream, ClientError> {
        let first = gnmi::SubscribeRequest {
            request: Some(gnmi::subscribe_request::Request::Subscribe(subscriptions)),
            ..Default::default()
        };
        // Half-closing after the first message makes some targets end the
        // subscription.
        let requests = tokio_stream::once(first).chain(tokio_stream::pending());
        let request = self.request(requests);
        let response = timed(self.rpc_timeout, self.inner.subscribe(request)).await?;
        Ok(response.into_inner())
    }
}

async fn timed<T>(
    limit: Duration,
    call: impl Future<Output = Result<T, tonic::Status>>,
) -> Result<T, ClientError> {
    tokio::time::timeout(limit, call)
        .await
        .map_err(|_| ClientError::new(ErrorClass::Timeout, "request timed out"))?
        .map_err(|status| ClientError::from_status(&status))
}
