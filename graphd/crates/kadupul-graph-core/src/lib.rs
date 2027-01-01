// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Kadupul Graph domain types.
//!
//! This crate has no I/O. It defines the values a fact can hold and the
//! contract between a connector, which reports what a source says, and the
//! engine, which decides identity and records facts. A connector depends on
//! this crate and on nothing else in the engine.

pub mod observation;
pub mod value;
