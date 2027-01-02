// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The daemon's Unix sockets: exclusive ownership, mode, and the check of the
//! peer's user id.

use std::fs::{DirBuilder, File, Permissions};
use std::io::{ErrorKind, IoSlice};
use std::os::unix::fs::{DirBuilderExt, FileTypeExt, PermissionsExt};
use std::path::{Path, PathBuf};
use std::pin::Pin;
use std::sync::Arc;
use std::task::{Context, Poll};
use std::time::{Duration, Instant};

use tokio::io::{AsyncRead, AsyncWrite, ReadBuf};
use tokio::net::{UnixListener, UnixStream};
use tokio::sync::{OwnedSemaphorePermit, Semaphore, mpsc};
use tokio_stream::wrappers::ReceiverStream;
use tokio_util::sync::CancellationToken;
use tonic::transport::server::Connected;

use crate::Error;

const REFUSAL_LOG_INTERVAL: Duration = Duration::from_secs(60);

/// Holds a directory for this process until it is dropped or the process
/// ends, however it ends.
#[derive(Debug)]
pub(crate) struct DirLock(#[expect(dead_code, reason = "held for its lock")] File);

impl DirLock {
    pub fn take(dir: &Path) -> Result<Self, Error> {
        let path = dir.join("graphd.lock");
        let file = File::options()
            .create(true)
            .truncate(false)
            .write(true)
            .open(&path)
            .map_err(|e| Error::new(format!("cannot open {}: {e}", path.display())))?;
        file.try_lock().map_err(|_| {
            Error::new(format!("another kadupul-graphd is using {}", dir.display()))
        })?;
        Ok(Self(file))
    }
}

pub(crate) fn create_dir(path: &Path, mode: u32) -> Result<(), Error> {
    DirBuilder::new()
        .recursive(true)
        .mode(mode)
        .create(path)
        .map_err(|e| Error::new(format!("cannot create {}: {e}", path.display())))
}

/// Refuses a directory that its mode opens to more users than `forbidden`
/// allows. `key` is the setting that names it.
pub(crate) fn check_mode(path: &Path, key: &str, forbidden: u32) -> Result<(), Error> {
    let mode = std::fs::metadata(path)
        .map_err(|e| Error::new(format!("cannot inspect {key} {}: {e}", path.display())))?
        .permissions()
        .mode()
        & 0o7777;
    let open = mode & forbidden;
    if open == 0 {
        return Ok(());
    }
    let who = match (open & 0o070 != 0, open & 0o007 != 0) {
        (true, true) => "its group and others",
        (true, false) => "its group",
        _ => "others",
    };
    Err(Error::new(format!(
        "{key} {} has mode {mode:04o}, which gives {who} access; remove it with: chmod {:04o} {}",
        path.display(),
        mode & !forbidden,
        path.display()
    )))
}

/// A socket that listens and is not yet reachable under its name.
#[derive(Debug)]
pub(crate) struct Prepared {
    listener: UnixListener,
    staged: PathBuf,
    path: PathBuf,
}

/// A reachable socket. Its file is removed when this is dropped.
#[derive(Debug)]
pub(crate) struct Published(PathBuf);

impl Drop for Published {
    fn drop(&mut self) {
        // A file that is already gone needs no removal, and a shutdown has
        // nobody to report another failure to.
        let _ = std::fs::remove_file(&self.0);
    }
}

fn remove_stale(path: &Path) -> Result<(), Error> {
    match std::fs::symlink_metadata(path) {
        Ok(meta) if meta.file_type().is_socket() => std::fs::remove_file(path)
            .map_err(|e| Error::new(format!("cannot replace {}: {e}", path.display()))),
        Ok(_) => Err(Error::new(format!(
            "{} exists and is not a socket",
            path.display()
        ))),
        Err(e) if e.kind() == ErrorKind::NotFound => Ok(()),
        Err(e) => Err(Error::new(format!(
            "cannot inspect {}: {e}",
            path.display()
        ))),
    }
}

/// Binds `name` in a private subdirectory, where its mode can be set before
/// anybody can connect. The caller holds the runtime directory's lock, so a
/// socket already there was left by a process that is gone.
pub(crate) fn prepare(runtime_dir: &Path, name: &str) -> Result<Prepared, Error> {
    // Short, because the system limits the length of a socket path.
    let staging = runtime_dir.join(".new");
    create_dir(&staging, 0o700)?;
    let path = runtime_dir.join(name);
    let staged = staging.join(name.replace("graphd", "").replace('-', ""));
    remove_stale(&staged)?;
    let listener = UnixListener::bind(&staged)
        .map_err(|e| Error::new(format!("cannot bind {}: {e}", staged.display())))?;
    std::fs::set_permissions(&staged, Permissions::from_mode(0o660))
        .map_err(|e| Error::new(format!("cannot set the mode of {}: {e}", path.display())))?;
    Ok(Prepared {
        listener,
        staged,
        path,
    })
}

impl Prepared {
    /// Makes the socket reachable, replacing one that a crash left behind in
    /// a single step.
    pub fn publish(self) -> Result<(UnixListener, Published), Error> {
        match std::fs::symlink_metadata(&self.path) {
            Ok(meta) if !meta.file_type().is_socket() => {
                return Err(Error::new(format!(
                    "{} exists and is not a socket",
                    self.path.display()
                )));
            }
            _ => {}
        }
        std::fs::rename(&self.staged, &self.path)
            .map_err(|e| Error::new(format!("cannot publish {}: {e}", self.path.display())))?;
        Ok((self.listener, Published(self.path)))
    }
}

/// The user this process runs as, read from a socket it holds both ends of.
pub(crate) fn own_uid() -> Result<u32, Error> {
    let credentials = UnixStream::pair().and_then(|(end, _other)| end.peer_cred());
    Ok(credentials
        .map_err(|e| Error::new(format!("cannot determine the daemon's user id: {e}")))?
        .uid())
}

/// A connection that counts towards the limit of its socket while it is open.
#[derive(Debug)]
pub(crate) struct Connection {
    stream: UnixStream,
    _place: OwnedSemaphorePermit,
}

impl Connected for Connection {
    type ConnectInfo = <UnixStream as Connected>::ConnectInfo;

    fn connect_info(&self) -> Self::ConnectInfo {
        self.stream.connect_info()
    }
}

impl AsyncRead for Connection {
    fn poll_read(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
        buf: &mut ReadBuf<'_>,
    ) -> Poll<std::io::Result<()>> {
        Pin::new(&mut self.stream).poll_read(cx, buf)
    }
}

impl AsyncWrite for Connection {
    fn poll_write(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
        buf: &[u8],
    ) -> Poll<std::io::Result<usize>> {
        Pin::new(&mut self.stream).poll_write(cx, buf)
    }

    fn poll_write_vectored(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
        bufs: &[IoSlice<'_>],
    ) -> Poll<std::io::Result<usize>> {
        Pin::new(&mut self.stream).poll_write_vectored(cx, bufs)
    }

    fn is_write_vectored(&self) -> bool {
        self.stream.is_write_vectored()
    }

    fn poll_flush(mut self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<std::io::Result<()>> {
        Pin::new(&mut self.stream).poll_flush(cx)
    }

    fn poll_shutdown(mut self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<std::io::Result<()>> {
        Pin::new(&mut self.stream).poll_shutdown(cx)
    }
}

/// Accepts connections from the allowed users until `shutdown`. A connection
/// from anybody else, or one beyond `limit`, is closed before a byte of it is
/// read.
pub(crate) fn accept(
    listener: UnixListener,
    socket: &'static str,
    allowed: Vec<u32>,
    limit: usize,
    shutdown: CancellationToken,
) -> ReceiverStream<std::io::Result<Connection>> {
    let (sender, receiver) = mpsc::channel(1);
    let places = Arc::new(Semaphore::new(limit));
    tokio::spawn(async move {
        let (mut refused, mut logged) = (0_u64, None::<Instant>);
        loop {
            let accepted = tokio::select! {
                () = shutdown.cancelled() => return,
                () = sender.closed() => return,
                accepted = listener.accept() => accepted,
            };
            let stream = match accepted {
                Ok((stream, _)) => stream,
                Err(error) => {
                    // Running out of file descriptors passes; the pause keeps
                    // the loop from spinning until it does.
                    tracing::warn!(socket, %error, "a connection was not accepted");
                    tokio::time::sleep(Duration::from_millis(100)).await;
                    continue;
                }
            };
            match stream.peer_cred() {
                Ok(peer) if allowed.contains(&peer.uid()) => {
                    let Ok(place) = places.clone().try_acquire_owned() else {
                        refused += 1;
                        // A client that keeps trying must not fill the log.
                        if logged.is_none_or(|at| at.elapsed() >= REFUSAL_LOG_INTERVAL) {
                            tracing::warn!(
                                socket,
                                limit,
                                refused,
                                "connections over limits.max_connections were closed"
                            );
                            (refused, logged) = (0, Some(Instant::now()));
                        }
                        continue;
                    };
                    let connection = Connection {
                        stream,
                        _place: place,
                    };
                    if sender.send(Ok(connection)).await.is_err() {
                        return;
                    }
                }
                Ok(peer) => {
                    tracing::warn!(socket, uid = peer.uid(), "a peer is not admitted");
                }
                Err(error) => {
                    tracing::warn!(socket, %error, "a peer has no credentials");
                }
            }
        }
    });
    ReceiverStream::new(receiver)
}
