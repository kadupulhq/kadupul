// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use std::os::unix::fs::symlink;
use std::path::Path;

use super::support::*;
use crate::credentials::open_beneath;

/// A link put in place after a path was resolved is not followed.
#[test]
fn opening_follows_no_link() {
    let outside = tempfile::tempdir().unwrap();
    let dir = tempfile::tempdir().unwrap();
    let root = dir.path().canonicalize().unwrap();
    write_private(&outside.path().join("secret"), "x");
    std::fs::create_dir(root.join("sub")).unwrap();
    write_private(&root.join("sub/real"), "x");
    symlink(outside.path().join("secret"), root.join("last")).unwrap();
    symlink(outside.path(), root.join("middle")).unwrap();

    assert!(open_beneath(&root, Path::new("sub/real")).is_ok());
    assert!(open_beneath(&root, Path::new("last")).is_err());
    assert!(open_beneath(&root, Path::new("middle/secret")).is_err());
    assert!(open_beneath(&root, Path::new("../secret")).is_err());
}
