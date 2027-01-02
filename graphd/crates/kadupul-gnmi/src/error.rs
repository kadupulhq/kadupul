// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Failure classes. Messages are fixed text: a server's status message or a
//! parser's excerpt could repeat a credential.

use std::error::Error as StdError;
use std::fmt;

use tonic::{Code, Status};

/// The fixed words reported as `SourcePhase::Degraded.error_class`.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ErrorClass {
    Tls,
    Auth,
    Unreachable,
    Protocol,
    Timeout,
    Credentials,
    /// A fault in this process, not in the target.
    Internal,
}

impl ErrorClass {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Tls => "tls",
            Self::Auth => "auth",
            Self::Unreachable => "unreachable",
            Self::Protocol => "protocol",
            Self::Timeout => "timeout",
            Self::Credentials => "credentials",
            Self::Internal => "internal",
        }
    }
}

/// A failed client operation.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ClientError {
    pub class: ErrorClass,
    pub detail: &'static str,
}

impl ClientError {
    pub(crate) const fn new(class: ErrorClass, detail: &'static str) -> Self {
        Self { class, detail }
    }

    pub(crate) fn from_status(status: &Status) -> Self {
        // A status with a source was produced locally by the transport, not
        // sent by the target.
        if let Some(source) = status.source() {
            if find_rustls(source) {
                return Self::new(ErrorClass::Tls, "TLS failure on the connection");
            }
            if status.code() == Code::Cancelled || status.code() == Code::DeadlineExceeded {
                return Self::new(ErrorClass::Timeout, "request timed out");
            }
            if status.code() != Code::OutOfRange {
                return Self::new(ErrorClass::Unreachable, "connection lost");
            }
        }
        match status.code() {
            Code::Unauthenticated | Code::PermissionDenied => {
                Self::new(ErrorClass::Auth, "target refused the credentials")
            }
            Code::Unavailable => Self::new(ErrorClass::Unreachable, "target is unavailable"),
            Code::DeadlineExceeded => Self::new(ErrorClass::Timeout, "request timed out"),
            Code::OutOfRange => Self::new(ErrorClass::Protocol, "message exceeds the size limit"),
            _ => Self::new(ErrorClass::Protocol, "target returned an error status"),
        }
    }

    pub(crate) fn from_connect(error: &tonic::transport::Error) -> Self {
        if find_rustls(error) {
            return Self::new(ErrorClass::Tls, "TLS handshake failed");
        }
        let mut next: Option<&(dyn StdError + 'static)> = Some(error);
        while let Some(current) = next {
            if let Some(io) = current.downcast_ref::<std::io::Error>() {
                // Only a TLS handshake ends this way once TCP is connected,
                // which is what a plaintext server looks like.
                if io.kind() == std::io::ErrorKind::UnexpectedEof {
                    return Self::new(ErrorClass::Tls, "connection closed during TLS handshake");
                }
                if io.kind() == std::io::ErrorKind::TimedOut {
                    return Self::new(ErrorClass::Timeout, "connect timed out");
                }
            }
            next = current.source();
        }
        Self::new(ErrorClass::Unreachable, "cannot connect to the target")
    }
}

fn find_rustls(error: &(dyn StdError + 'static)) -> bool {
    let mut next = Some(error);
    while let Some(current) = next {
        if current.is::<rustls::Error>() {
            return true;
        }
        // `io::Error::source` skips the wrapped error itself.
        if let Some(inner) = current
            .downcast_ref::<std::io::Error>()
            .and_then(std::io::Error::get_ref)
            && find_rustls(inner)
        {
            return true;
        }
        next = current.source();
    }
    false
}

impl fmt::Display for ClientError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{}: {}", self.class.as_str(), self.detail)
    }
}

impl StdError for ClientError {}
