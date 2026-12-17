# Deploy assets

Non-core deployment tooling kept out of the repository root.

| Path    | Purpose                                                                   |
| ------- | ------------------------------------------------------------------------- |
| `oci/`  | All-in-one OCI image (`Dockerfile`, compose, `build.sh`, entrypoint bins) |
| `demo/` | Full demo: Wings, seeded servers/webspaces/fake Proxmox, reset loop       |
| `signing/` | Activation keys and release signatures (`fp-keys.py`, run on the owner's PC) |

Core app compose files remain at the repo root (`docker-compose.yml`, `docker-compose.v2.*.yml`).
