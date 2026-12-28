<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Collector listener pilot

This Apache 2.4 include is disabled. No service loads it. The private
`/opt/kadupul-collector/intake.php` entry point does not ship. Keep the
listener offline until an operator provisions that entry point, the collector
registry, active assignments, durable replay protection and a storage policy.

## Isolated transport check

From the repository root, run the check as an unprivileged user. It requires
Python 3.10 or later, OpenSSL, Apache 2.4 and PHP-FPM. Set `PHP_FPM` to the
installed executable. For a PHP installation managed by mise, run

```sh
PHP_FPM="$(mise which php-fpm)" python3 -B tests/security/collector_mtls.py
```

The test uses standard Python modules, temporary certificate authorities and
a disposable PHP probe. It starts Apache on loopback and PHP-FPM on a private
Unix socket, then removes the fixture. Set `HTTPD` and `APACHE_MODULES` for
nonstandard installations. A successful run prints
`Collector mTLS, identity isolation, peer network and route checks passed.`
Check the [application tests](../../docs/architecture/collector-assurance.md#verify-the-pilot-locally)
separately for device permissions and storage behavior.

On macOS with Apache 2.4.67 and LibreSSL 3.3.6, the Python 3.14.11
client passed with OpenSSL 3.5.10. A build linked against OpenSSL 4.1.1
failed during the TLS handshake. Keep certificate and hostname verification
enabled when checking interoperability.

## Deployment contract

Use a dedicated Apache instance with an empty document root and no other
virtual hosts, application aliases, forwarding proxies or shared FastCGI pools.
Load an MPM, mod_ssl, mod_authz_core, mod_headers, mod_rewrite, mod_proxy and mod_proxy_fcgi.
Supply site-specific values before including `apache.conf`. This example
allows loopback only.

```apache
Define CollectorListen 127.0.0.1:8443
Define CollectorHost collector.example.test
Define CollectorNetwork 127.0.0.1/32
Define CollectorEmptyRoot /var/empty/kadupul
Define CollectorTLS /etc/kadupul/collector-tls
Define CollectorSocket /run/kadupul-collector/intake.sock
```

- Bind a private address and allow only the collector subnet at the firewall.
  Apache checks the connection peer even if a client supplies forwarding
  headers. Restrict collector egress to approved devices and this listener.
  Collectors need no central database password, RRD mount or interactive session.
- Put the server chain in `server.crt`, its restricted key in `server.key`
  and only the dedicated client CA certificate in `collectors.crt`. Keep
  signing keys offline. Each client keeps its own key and verifies the server
  hostname. Issue short-lived client-auth certificates directly from that CA
  with one unique subject CN matching `[a-z][a-z0-9-]{0,62}`. Disable a
  compromised collector in the registry immediately. This template does not
  implement revocation distribution.
- Run a separate unprivileged FPM pool with `clear_env = yes` and a Unix
  socket accessible only to the dedicated Apache worker and the pool.
  Deny other processes access to both socket and directory. Do not expose
  FastCGI over TCP. Do not copy signing keys or device credentials into FPM.
- Send HTTP/1.1 `POST /collector/v1/samples` with `application/json` and
  a fixed Content-Length up to 65536 bytes. Chunked input is refused. Apache supplies [FastCGI parameters](https://httpd.apache.org/docs/2.4/mod/mod_proxy_fcgi.html#proxyfcgisetenvif)
  `KADUPUL_COLLECTOR_ID` and `SSL_CLIENT_VERIFY` from the
  [verified client certificate](https://httpd.apache.org/docs/2.4/mod/mod_ssl.html).
  The handler must ignore every HTTP identity claim, require `SUCCESS` and
  resolve the certified ID to its site and authorized assignment on the server.
  Network location and possession of a certificate alone do not grant writes.

Before rollout, exercise allow and deny cases on the actual private network,
enforce site rate limits, check certificate rotation and verify that other
local users cannot reach the socket. To withdraw, close the firewall, stop
the dedicated listener and pool, and invalidate assignments.
