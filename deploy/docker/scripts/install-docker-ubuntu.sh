#!/usr/bin/env bash
set -euo pipefail

curl -fsSL https://get.docker.com | bash
systemctl enable --now docker
docker version
docker compose version

