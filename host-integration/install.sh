#!/bin/bash

set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd)"

PREFIX="${REPO_ROOT}/host-integration"

if [[ "${EUID}" -ne 0 ]]; then
    echo "ERROR: install.sh must be run as root." >&2
    echo "       Use: sudo ./host-integration/install.sh" >&2
    exit 1
fi

echo "Installing Jen-X host integration..."
echo "Repository: ${REPO_ROOT}"
echo

# ---------------------------------------------------------------------------
# Required source files
# ---------------------------------------------------------------------------

required_files=(
    install -o root -g root -m 0755 \
        "${PREFIX}/usr/local/sbin/jenx-web-gateway.php" \
        /usr/local/sbin/jenx-web-gateway.php

    install -o root -g root -m 0755 \
        "${PREFIX}/usr/local/sbin/jenx-web-bridge" \
        /usr/local/sbin/jenx-web-bridge

    install -o root -g root -m 0644 \
        "${PREFIX}/etc/systemd/system/jenx-web-gateway.service" \
        /etc/systemd/system/jenx-web-gateway.service

    install -o root -g root -m 0440 \
        "${PREFIX}/sudoers.d/jenx-web-bridge" \
        /etc/sudoers.d/jenx-web-bridge
)

for file in "${required_files[@]}"; do
    if [[ ! -f "${file}" ]]; then
        echo "ERROR: Required file is missing:" >&2
        echo "       ${file}" >&2
        exit 1
    fi
done

# ---------------------------------------------------------------------------
# Install directories
# ---------------------------------------------------------------------------

install -d -m 0755 /usr/local/sbin
install -d -m 0755 /etc/systemd/system
install -d -m 0755 /etc/sudoers.d
install -d -m 0755 /run/jenx

# ---------------------------------------------------------------------------
# Install host scripts
# ---------------------------------------------------------------------------

install -o root -g root -m 0755
    "${PREFIX}/usr/local/sbin/jenx-web-gateway.php"
    /usr/local/sbin/jenx-web-gateway.php

install -o root -g root -m 0755
    "${PREFIX}/usr/local/sbin/jenx-web-bridge"
    /usr/local/sbin/jenx-web-bridge

# ---------------------------------------------------------------------------
# Install systemd unit
# ---------------------------------------------------------------------------

install -o root -g root -m 0644
    "${PREFIX}/etc/systemd/system/jenx-web-gateway.service"
    /etc/systemd/system/jenx-web-gateway.service

# ---------------------------------------------------------------------------
# Install sudoers configuration
# ---------------------------------------------------------------------------

install -o root -g root -m 0440
    "${PREFIX}/sudoers.d/jenx-web-bridge"
    /etc/sudoers.d/jenx-web-bridge

# Validate sudoers before continuing.
if ! visudo -cf /etc/sudoers.d/jenx-web-bridge >/dev/null; then
    echo "ERROR: Installed sudoers file failed validation." >&2
    exit 1
fi

# ---------------------------------------------------------------------------
# Reload systemd
# ---------------------------------------------------------------------------

systemctl daemon-reload

# ---------------------------------------------------------------------------
# Enable and restart the gateway
# ---------------------------------------------------------------------------

systemctl enable jenx-web-gateway.service >/dev/null
systemctl restart jenx-web-gateway.service

# ---------------------------------------------------------------------------
# Verification
# ---------------------------------------------------------------------------

echo
echo "Verifying installation..."

if ! systemctl is-active --quiet jenx-web-gateway.service; then
    echo "ERROR: jenx-web-gateway.service is not active." >&2
    systemctl status jenx-web-gateway.service --no-pager >&2 || true
    exit 1
fi

if [[ ! -S /run/jenx/web.sock ]]; then
    echo "ERROR: /run/jenx/web.sock was not created." >&2
    exit 1
fi

socket_mode="$(stat -c '%a' /run/jenx/web.sock)"
socket_owner="$(stat -c '%U:%G' /run/jenx/web.sock)"

if [[ "${socket_mode}" != "660" ]]; then
    echo "ERROR: Unexpected socket mode: ${socket_mode}" >&2
    exit 1
fi

if [[ "${socket_owner}" != "www-data:www-data" ]]; then
    echo "ERROR: Unexpected socket ownership: ${socket_owner}" >&2
    exit 1
fi

echo "  systemd service : active"
echo "  socket           : /run/jenx/web.sock"
echo "  socket owner     : ${socket_owner}"
echo "  socket mode      : ${socket_mode}"
echo
echo "Jen-X host integration installed successfully."
