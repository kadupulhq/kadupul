// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Unit tests against an in-crate server. They show that this crate behaves as
//! its authors read the gNMI specification, not that any real target does.

#![allow(
    clippy::unwrap_used,
    clippy::expect_used,
    clippy::panic,
    deprecated,
    missing_debug_implementations
)]

mod arch;
mod beneath;
mod connector;
mod projection;
mod review;
mod security;
mod support;
