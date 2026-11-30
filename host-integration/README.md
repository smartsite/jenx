# Jen-X Host Integration

This directory contains the **host-level integration required by Jen-X V2**.

The files here are deliberately kept outside `/var/www/jenx` on the target host because they interact with host services, systemd, sudo, Docker, and the Unix socket used by the Jen-X web container.

The repository is the source of truth for these files.

## Architecture

The Jen-X web UI does not access Docker directly.

The request path is:

```text
Browser
   |
   v
jenx-web container
   |
   | /run/jenx/web.sock
   v
jenx-web-gateway.service
   |
   | sudo
   v
jenx-web-bridge
   |
   | docker compose run --rm
   v
Jen-X controller container
   |
   v
jenx-api.php
   |
   v
Jen-X operation
```

This separation is intentional:

- The web container has no Docker socket access.
- The host gateway owns the privileged boundary.
- The bridge invokes the Jen-X controller through Docker.
- The Jen-X controller performs the actual operation.

## Files

### `usr/local/sbin/jenx-web-gateway.php`

Host-side Unix socket gateway.

It:

1. Creates `/run/jenx/web.sock`.
2. Accepts JSON requests from the web container.
3. Validates the requested Jen-X command against an allow-list.
4. Escapes all command arguments.
5. Invokes `jenx-web-bridge` through `sudo`.
6. Returns the controller's stdout, stderr and exit status as JSON.

### `usr/local/sbin/jenx-web-bridge`

Privileged bridge between the host gateway and the Jen-X controller container.

The bridge changes to `/var/www/jenx` and executes:

```text
docker compose run --rm jenx /var/www/jenx/jenx-api.php <command> ...
```

The bridge is intentionally small. It should not contain Jen-X business logic.

### `etc/systemd/system/jenx-web-gateway.service`

Runs the host gateway as a systemd service.

The service owns the Unix socket and provides the persistent gateway used by the Jen-X web container.

### `sudoers.d/jenx-web`

Defines the narrowly scoped sudo permission required for the gateway to invoke:

```text
/usr/local/sbin/jenx-web-bridge
```

The web container does not receive general sudo or Docker access.

### `install.sh`

Installs or updates the host integration files and systemd configuration.

It does **not** install or overwrite Jen-X application source.

It also does not create or replace:

```text
/etc/jenx/jenx.env
```

because that file contains host-specific configuration and secrets.

## Command allow-list

The gateway contains an explicit command allow-list.

The V2 command set currently includes:

```text
deploy
promote
rollback
status
build
build-list
build-status
```

When a new command is added to `jenx-api.php`, the corresponding host gateway allow-list must also be updated.

This is important.

The host gateway is a security boundary, so a command existing in `jenx-api.php` does **not** automatically make it available through the web interface.

For example, if `jenx-api.php` supports:

```text
build <release-tag> <source-commit>
```

then the gateway must explicitly permit:

```text
build
```

as well.

## Host-specific configuration

The following items are intentionally **not repository source**:

```text
/etc/jenx/jenx.env
/run/jenx/
/var/www/jenx/state/
/var/www/jenx/state/builds/
/var/www/jenx/state/environments/
Docker images
Docker volumes
TLS certificates
GitHub credentials/tokens
environment-specific FOUNDD configuration
```

These must be configured separately for each host.

In particular, never commit `/etc/jenx/jenx.env` or any GitHub/API credentials to this repository.

## Installation

Run the installer from the root of a checked-out Jen-X repository:

```bash
cd /var/www/jenx
sudo ./host-integration/install.sh
```

The installer should be run as root via `sudo`.

It installs the host integration files and reloads/restarts the gateway service.

It does not modify:

```text
/var/www/jenx
/etc/jenx/jenx.env
/var/www/jenx/state
```

except for the host integration files explicitly managed by this directory.

## Verification

After installation:

```bash
sudo systemctl status jenx-web-gateway.service
```

Check the socket:

```bash
sudo ls -l /run/jenx/web.sock
```

Expected ownership/permissions are:

```text
www-data:www-data
0660
```

Check the service:

```bash
sudo systemctl is-active jenx-web-gateway.service
```

Expected:

```text
active
```

The controller itself can be tested independently from the host integration:

```bash
cd /var/www/jenx

sudo docker compose run --rm jenx \
    /var/www/jenx/jenx-api.php \
    status
```

A build can similarly be dispatched directly:

```bash
sudo docker compose run --rm jenx \
    /var/www/jenx/jenx-api.php \
    build \
    <release-tag> \
    <full-source-commit-sha>
```

A successful build dispatch reports that GitHub accepted the dispatch request. It does not mean the GitHub build has completed.

## Updating Jen-X

When Jen-X V2 gains host-dependent functionality:

1. Update the corresponding file under `host-integration/`.
2. Update the command allow-list if required.
3. Update this README if the host requirements change.
4. Commit the changes together with the corresponding Jen-X application changes.
5. Deploy the repository version to the target host.
6. Run the verification checks.

Do not make undocumented edits directly to `/usr/local/sbin` or `/etc/systemd/system` on a production host.

If a host-specific change is genuinely required, document it here before treating the host as equivalent to the reference VM.

## Migration principle

A Jen-X installation consists of two parts:

```text
Jen-X repository
    +
host-specific configuration
```

The repository must contain all **versioned application and host-integration logic**.

The target host supplies only the **machine-specific configuration and state**.

This distinction prevents a situation where the application works on the reference VM but silently fails on another host because an undocumented privileged integration was left behind.

## Reference installation

The Debian 12 development VM is the reference installation for Jen-X V2 host integration.

Changes discovered while migrating Jen-X V2 to another host should be evaluated against this reference installation and, when they are genuinely part of Jen-X, incorporated into this directory.

## Security

Do not weaken the security boundary to solve an installation problem.

In particular:

- Do not give the web container access to `/var/run/docker.sock`.
- Do not add `www-data` to the Docker group.
- Do not grant broad sudo permissions.
- Do not commit `/etc/jenx/jenx.env`.
- Do not commit GitHub tokens or other credentials.
- Keep the gateway command allow-list explicit.

The purpose of this host integration is to provide the minimum privileged path required by Jen-X.
