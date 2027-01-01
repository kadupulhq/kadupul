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
    /// The caller stopped waiting.
    Cancelled,
}

impl std::fmt::Display for StoreError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::NotFound => f.write_str("not found"),
            Self::Cancelled => f.write_str("cancelled"),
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
        match error.sqlite_error_code() {
            Some(ErrorCode::OperationInterrupted) => Self::Cancelled,
            Some(code) => Self::Unavailable(format!("storage failure: {code:?}")),
            None => Self::Unavailable("storage failure: a stored row is malformed".into()),
        }
    }
}

pub type Result<T> = std::result::Result<T, StoreError>;
