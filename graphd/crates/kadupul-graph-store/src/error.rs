// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use rusqlite::ErrorCode;

/// Why the store refused or failed an operation. No variant carries an
/// observed value, a credential or a filesystem path.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StoreError {
    /// It does not exist, or the caller may not know that it does.
    NotFound,
    /// The request is malformed.
    Invalid(String),
    /// The request is well formed and the present state does not allow it.
    Precondition(String),
    /// The stored revision is not the one the caller read.
    Conflict(String),
    AlreadyExists(String),
    /// A size or work budget was reached before any answer could be given.
    Exhausted(String),
    /// The store cannot be read or written now. Nothing was applied.
    Unavailable(String),
    /// The same, when SQLite said why. `code` is the name of its error code.
    Storage {
        code: String,
        fault: Option<Fault>,
    },
    /// The caller stopped waiting.
    Cancelled,
}

/// A condition outside what was being written that keeps the store from
/// committing.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Fault {
    Locked,
    Full,
    ReadOnly,
    Damaged,
    Io,
}

impl Fault {
    /// The word `GetStatus` and the log use.
    #[must_use]
    pub fn class(self) -> &'static str {
        match self {
            Self::Locked => "locked",
            Self::Full => "full",
            Self::ReadOnly => "readonly",
            Self::Damaged => "damaged",
            Self::Io => "io",
        }
    }
}

impl StoreError {
    /// What keeps the store from committing, if this error says that
    /// something does. A refused or cancelled change says nothing about it.
    pub(crate) fn fault(&self) -> Option<Fault> {
        match self {
            Self::Storage { fault, .. } => *fault,
            Self::Unavailable(_) => Some(Fault::Io),
            _ => None,
        }
    }
}

impl std::fmt::Display for StoreError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::NotFound => f.write_str("not found"),
            Self::Cancelled => f.write_str("cancelled"),
            Self::Storage { code, .. } => write!(f, "storage failure: {code}"),
            Self::Invalid(why)
            | Self::Precondition(why)
            | Self::Conflict(why)
            | Self::AlreadyExists(why)
            | Self::Exhausted(why)
            | Self::Unavailable(why) => f.write_str(why),
        }
    }
}

impl std::error::Error for StoreError {}

impl From<rusqlite::Error> for StoreError {
    fn from(error: rusqlite::Error) -> Self {
        // SQLite's own text can quote SQL or a path, so only the error class
        // leaves this function.
        let Some(code) = error.sqlite_error_code() else {
            return Self::Storage {
                code: "a stored row is malformed".into(),
                fault: Some(Fault::Damaged),
            };
        };
        let fault = match code {
            ErrorCode::OperationInterrupted => return Self::Cancelled,
            ErrorCode::DatabaseBusy | ErrorCode::DatabaseLocked => Some(Fault::Locked),
            ErrorCode::DiskFull => Some(Fault::Full),
            ErrorCode::ReadOnly => Some(Fault::ReadOnly),
            ErrorCode::DatabaseCorrupt | ErrorCode::NotADatabase => Some(Fault::Damaged),
            // These depend on the change itself, not on the device.
            ErrorCode::ConstraintViolation | ErrorCode::TooBig | ErrorCode::TypeMismatch => None,
            _ => Some(Fault::Io),
        };
        Self::Storage {
            code: format!("{code:?}"),
            fault,
        }
    }
}

pub type Result<T> = std::result::Result<T, StoreError>;
