# Environment and Orchestration Preflight (Phase 0)

Recorded: 2026-11-30 (US local) / 2026-12-01 UTC. Root agent: Claude Opus 5.5, native Windows, T3 Code server 0.1.13.

> **Public-repo sanitization (2026-12-01):** host-specific values (IPs, host name, T3 environment/project IDs, T3 relay endpoint, the temple's ChMeetings org/form IDs) are replaced by placeholders such as `<HOST_WIFI_IP>` and `<T3_WSL_ENV_ID>`. The real values live in the git-ignored `docs/project/ENVIRONMENT.local.md` on the owner's Windows clone. Git history was rewritten once before publication (git filter-repo), so the smoke-artifact SHA-256 below refers to its pre-sanitization content.

## Host

| Item | Value |
|---|---|
| OS | Windows 11 Pro 10.0.26300 (Spanish locale output) |
| CPU | Intel i7-10700, 8 cores / 16 logical |
| RAM | 15.7 GB total; **~2.3–2.8 GB free** during preflight; commit 27.6 / 39.6 GB |
| Disk C: | 158 GB free |
| Hypervisor | Present (Hyper-V running). PowerShell `Get-VM` works; session is elevated (admin). |
| Hyper-V switches | `Default Switch` (internal/NAT), `WSL (Hyper-V firewall)` (internal) |
| Existing VMs | `VS Emulator 5-inch KitKat…` (Off, 2 GB) — unrelated, untouched |
| Networks | Wi-Fi <HOST_WIFI_IP>/24 (Private profile), Tailscale <TAILSCALE_IP>, VPN-like `Local Area Connection` <VPN_IP> (Public) |
| Browsers | Chrome, Edge installed |
| Tools (Windows) | git 2.38.1, gh (logged in as `ruoshui-git`, scopes repo/workflow), node via nvm4w, dotnet, python (pyenv-win shim is broken for `python -c`), choco, winget. **No PHP/Composer.** |
| Veyon | Not installed |

## WSL2

| Item | Value |
|---|---|
| WSL | 2.7.8.0, kernel 6.18.33.1-1, systemd enabled |
| Distro | `Ubuntu` (24.04.4 LTS), only distro, user `ruoshui` |
| Resources seen inside | 13 GiB RAM, 8 GiB swap (3.3 GiB in use), 16 CPUs, 861 GB free on `/` |
| `.wslconfig` | `memory=14GB`, `swap=8GB`, `networkingMode=nat`, `dnsTunneling=true`, `localhostForwarding=true`, `autoMemoryReclaim=gradual` (unchanged) |
| Windows-side `vmmemWSL` | ~3.2 GB working set |
| Tools (WSL) | git 2.43, gh (logged in), node 26.13, python3, codex, claude, docker. **No PHP/Composer/sqlite3 CLI/Chromium.** |
| Existing workloads | **ERPNext Docker stack `temple_inventory_wsl-*` (6 containers, ports 8000/8080)**, VS Code server, other Codex/Claude sessions, T3 WSL runtime (port 3774) |

Implication: WSL is shared with live, unrelated work. **Do not restart WSL or run `wsl --shutdown` without coordinating with the owner.** Avoid ports 8000, 8080, 3774.

## T3 Code orchestration

- Windows environment: `<T3_WIN_ENV_ID>` (<HOST_NAME>).
- WSL environment: `<T3_WSL_ENV_ID>` ("<HOST_NAME> WSL (Ubuntu)"), linked full-access after the owner enabled **Settings → Labs → Linked environments** (link expires 2026-12-31; relink with `t3_environment_link` if needed).
- T3 projects: Windows `<T3_WIN_PROJECT_ID>` → `C:\Users\Ruoshui\code\TempleDigitalServices`; WSL `mcp:<T3_WSL_PROJECT_ID>` → `/home/ruoshui/code/TempleDigitalServices`.

### Providers (both environments)

| Instance | Notes |
|---|---|
| `codex` | Windows: "Codex (Codex app login)". **In WSL, `codex` = "Codex Plus (personal)"** → `gpt-6-luna` only. |
| `codex_personal` | Windows only ("Codex Plus (personal)") → `gpt-6-luna` only. |
| `codex_ws1`..`codex_ws4` | Authenticated; `gpt-6.2-sol`, `gpt-6-luna`, others; `serviceTier: priority` supported. |
| `codex_ws5` | Authenticated by the owner on 2026-12-01 (both environments; Sol + Luna, priority tier). Usable for workers or orchestrators. |
| `claudeAgent` | Opus 5.5 / Sonnet 5.5 / Fable 5.2 / Haiku 5.5. Never use fastMode for subagents. |

### Delegation capability findings

| Capability | Result |
|---|---|
| Cross-environment `delegate_task` (Windows root → WSL) | Works once Linked environments is enabled. Before enabling: `capability_denied`. |
| Cross-environment with `isolation: "worktree"` | **Rejected**: "A task in a linked environment runs in that project's checkout; isolation worktree is not supported there." |
| Strategy | Root delegates to a **WSL-resident Sol orchestrator** (shared WSL checkout), which creates local worktree-isolated workers. See smoke-test results below. |
| Nested delegation inside WSL with `isolation: "worktree"` | **Works.** Worktrees land in `/home/ruoshui/.t3/worktrees/TempleDigitalServices/t3-*` on branch `t3/<slug>`. |
| Windows-local delegates (no environmentId) | Work (used for Phase 1 research tasks). They run on Windows. |

### Smoke test (2026-12-01 03:33–03:36 UTC) — PASSED, independently verified by root

1. Root (Claude Opus, native Windows) → `delegate_task` to WSL env, `codex_ws1` / `gpt-6.2-sol`, priority tier, shared WSL checkout. Task `…remote-delegate:34c20a61…`, WSL thread `mcp:launch:b8f6c8ab…`.
2. WSL Sol verified Linux (`6.18.33.1-microsoft-standard-WSL2`, user `ruoshui`, cwd `/home/ruoshui/code/TempleDigitalServices`, branch `main`), generated nonce `61b5df7c4b94d03d`.
3. WSL Sol → nested `delegate_task`, `codex_ws2` / `gpt-6-luna`, `isolation: "worktree"`, no environmentId. Child ran in `/home/ruoshui/.t3/worktrees/TempleDigitalServices/t3-b8cb54b1-c71fc3ecca298fed` on branch `t3/nested-worker-smoke`, wrote `docs/phase0/smoke/nested-worker.txt`, committed `faa9a01`, pushed.
4. WSL Sol verified nonce and SHA-256 (`50f084a2…455083a`) from `origin`; its own checkout stayed clean on `main`.
5. Root independently fetched on Windows, re-read the artifact from `origin/t3/nested-worker-smoke`, recomputed the SHA-256 (match), and confirmed the WSL worktree listing. Evidence merged to `main` (`2b40103`); the worktree and local branch were then removed.

Not attempted: a third delegation level, and stopping WSL (see below).

## Git

- Local repo initialized on Windows; `.gitattributes` pins LF (Windows has `core.autocrlf` on).
- Private GitHub repo: https://github.com/ruoshui-git/TempleDigitalServices (visibility verified PRIVATE).
- WSL clone at `/home/ruoshui/code/TempleDigitalServices` (Linux filesystem), synchronized via GitHub `origin`. Neither OS touches the other's working directory.

## External service checks

- ChMeetings test form (GET only, no submission): HTTP 200, **no `X-Frame-Options` and no CSP `frame-ancestors`** header on the document → iframe embedding plausible; must be confirmed in a real browser (third-party cookies, nested resources).

## Resource assessment

- Physical RAM (15.7 GB) is the binding constraint, not CPU or disk. Windows had only 2.3–2.8 GB free with WSL using ~3.2 GB.
- `.wslconfig` allows WSL up to 14 GB, which in the worst case could starve Windows, T3 and a Hyper-V VM. `autoMemoryReclaim=gradual` mitigates cache growth.
- Expected development load: each heavy worker (Composer/npm install, Vite build, Pest, one Playwright Chromium) ≈ 1–1.5 GB peak; the ERPNext stack ≈ 1.5–2 GB.
- **Decision for now: no `.wslconfig` change.** Changing it requires `wsl --shutdown`, which would interrupt the ERPNext stack and other sessions. Instead cap concurrency at **≤ 3 heavy WSL workers** and run Playwright suites one at a time.
- Proposed profiles (apply only with owner approval, when WSL is idle):
  - *Development*: `memory=10GB`, `processors=12`, `swap=8GB` — leaves ~5.5 GB for Windows, T3 and the browsers.
  - *Integration/final testing*: `memory=7GB`, `processors=8` — frees room for a 2.5–3 GB Hyper-V kiosk VM, Veyon and Windows browsers.
  - Restoration: the original file content is recorded in the WSL2 table above; restore it verbatim, then `wsl --shutdown`.

## WSL stop/restart resilience (tested 2026-12-01, owner-authorized)

Procedure: back up `.wslconfig` → apply the dev profile → `wsl --shutdown` (03:51:42 UTC) → observe → restart.

| Check | Result |
|---|---|
| Root agent (Windows) keeps working while WSL is down | ✅ Root kept running tools, editing files and using git throughout |
| WSL restarts with the new limits | ✅ `nproc` = 12, MemTotal ≈ 10 GB (9.7 GiB) |
| ERPNext Docker stack recovers | ✅ All 6 containers came back automatically |
| First restart | ⚠️ `wsl -l` showed *Running* within seconds of shutdown. The next `wsl.exe` call hung, then failed with `Wsl/Service/E_UNEXPECTED`. A second `wsl --shutdown` followed by a normal start worked. |
| T3 WSL backend (`server-child-wsl_Ubuntu`) and its relay tunnel | ❌ **Not restarted automatically.** The child log stops at 03:51:42 "backend child process failure". The link reports `unreachable` and calls fail with "did not answer at …t3coderelay.com". It needs the owner to restart the WSL backend from the T3 desktop app. |

**Recovered without the owner:** running the WSL runtime's own `t3 serve --mode desktop --host 0.0.0.0 --port 3774` as a transient systemd user unit (`t3-serve`) re-registered the T3 Connect tunnel, and `t3_environment_read` on `<T3_WSL_ENV_ID>…` succeeded (00:02 local, 2026-12-01). This is scripted in `tools/dev/t3-wsl-serve.sh start|stop|status`. If the desktop app later starts its own WSL backend, stop the unit first, because both bind port 3774.

Lessons for future restarts:
- Expect to restart the T3 WSL backend by hand afterwards, and verify with `t3_environment_read` on env `<T3_WSL_ENV_ID>…`, not with `pgrep -f`. The pgrep probe gave a false positive by matching its own `bash -c` command line.
- Don't restart WSL while WSL delegates are active.

## Host configuration applied for the demo (2026-12-01, owner-approved Q2, D-014)

The earlier resource figures and repository visibility record the initial preflight. The repository subsequently became public under D-012. The Windows integration host now uses the approved 7 GiB / 8-processor WSL profile. The original and development profile backups remain in the Windows user directory. To restore the previous development profile, copy `%USERPROFILE%\.wslconfig.bak-dev-profile-10GB` to `%USERPROFILE%\.wslconfig`. The original pre-project file is `.wslconfig.bak-2026-12-01-before-tds` in the same directory. Coordinate with WSL users before running `wsl --shutdown`, then restart the distribution and its T3 backend as described above.

| Change | State | Reversal |
|---|---|---|
| Demo runtime installed in `%LOCALAPPDATA%\TempleDigitalServices` (FrankenPHP 1.13.6 / PHP 8.5.13; private ACLs) | Done, seeded | Delete the folder after `Stop-Demo.ps1` (and untrust the CA first) |
| Windows Firewall: 2 inbound rules, group `TDS-Demo-<root id>-8110` | **Applied.** Wi-Fi: Private, local `<HOST_WIFI_IP>`, remote its /24. Default Switch: Public, local gateway IP, remote its /20. TCP 8110/8111/8112/8120/8121 only; program = the runtime's `frankenphp.exe` | `Start-Demo.ps1 -RemoveFirewall` (elevated) |
| Local CA in `CurrentUser\Root` (`Caddy Local Authority - 2026 ECC Root`) | **Applied 2026-12-01** (owner confirmed the Windows dialog). The local thumbprint is recorded in `trusted-ca.json`. Windows system-store HTTPS (no `--cacert`) returns 200 on loopback, Wi-Fi and Default Switch addresses | Run `Install-Runtime.ps1 -Untrust` from the same Windows user account with the original `-DataRoot` if one was supplied. Do this before deleting the runtime root that contains `trusted-ca.json`. |

Verification with the demo running:
- Listeners bound only to 127.0.0.1, the Wi-Fi IP and the Default Switch IP. No `0.0.0.0`, no Caddy admin port 2019.
- `/up` and `/s/` return 200 over HTTPS on both LAN IPs, validated against the local CA.
- HTTP `:8120/s/` → 200; staff paths redirect (308/301) to HTTPS.
- Note: Windows `curl` (Schannel) needs `--ssl-no-revoke` for a local CA, which has no revocation endpoint. Browsers don't hard-fail on this.
- The scoped runtime firewall rules also include the Service Desk mock HTTPS listener on port 8112. The Hyper-V guest reached both the Service Desk and mock HTTPS listeners. Physical phone and off-network verification remain open.
