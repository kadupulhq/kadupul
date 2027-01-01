// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Calls a running daemon by hand.
//!
//! ```text
//! cargo run -p kadupul-graphd --example client -- <socket> status
//! cargo run -p kadupul-graphd --example client -- <socket> create-scope <name>
//! cargo run -p kadupul-graphd --example client -- <socket> scopes
//! ```

#![allow(clippy::print_stdout, clippy::print_stderr)]

use std::path::PathBuf;

use hyper_util::rt::TokioIo;
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::graph_read_client::GraphReadClient;
use tokio::net::UnixStream;
use tonic::transport::Endpoint;
use tower::service_fn;

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let args: Vec<&str> = args.iter().map(String::as_str).collect();
    let (socket, rest) = args.split_first().ok_or("usage: client <socket> <call>")?;
    let socket = PathBuf::from(socket);
    // The address is unused: the connector always opens the socket.
    let channel = Endpoint::from_static("http://localhost")
        .connect_with_connector(service_fn(move |_| {
            let socket = socket.clone();
            async move { UnixStream::connect(socket).await.map(TokioIo::new) }
        }))
        .await?;
    let mut admin = GraphAdminClient::new(channel.clone());
    match rest {
        ["status"] => println!(
            "{:#?}",
            admin
                .get_status(v1::GetStatusRequest {})
                .await?
                .into_inner()
        ),
        ["create-scope", name] => {
            let request = v1::CreateScopeRequest {
                actor: Some(v1::Actor {
                    principal: "console:client-example".into(),
                    request_id: String::new(),
                }),
                idempotency_key: format!("client-example-{name}"),
                name: (*name).into(),
                kind: "site".into(),
                ..Default::default()
            };
            println!("{:#?}", admin.create_scope(request).await?.into_inner());
        }
        ["scopes"] => {
            let root = admin
                .get_status(v1::GetStatusRequest {})
                .await?
                .into_inner()
                .root_scope_id;
            let request = v1::ListScopesRequest {
                access: Some(v1::AccessContext {
                    principal: "console:client-example".into(),
                    grants: vec![v1::ScopeGrant {
                        scope_id: root.clone(),
                        effect: v1::Effect::Allow.into(),
                        inherit: true,
                    }],
                    ..Default::default()
                }),
                parent_id: root,
                ..Default::default()
            };
            let listed = GraphReadClient::new(channel).list_scopes(request).await?;
            println!("{:#?}", listed.into_inner().scopes);
        }
        _ => return Err("the calls are status, create-scope <name> and scopes".into()),
    }
    Ok(())
}
