# Shri Amman Dhall Mill ERP: start here

Any Claude session or account working in this folder: read these before doing anything.

1. `context.md`: the whole project A to Z: client, every owner request and decision, stack, database, routes,
   screens, AI, deploy, every release, problems and fixes, pending work, standing rules. Sections T, U and V cover the
   10 Dec 2026 review fixes (briefs A to J), Razorpay, WhatsApp and live voice.
2. `docs/SYSTEM-ARCHITECTURE.md`: the system as built (diagrams, roles, flows, AI, security, deploy).
3. `docs/tasks/README.md`: rules for Codex workers and the briefs A to J.
4. The previous chat (local only, not in git): `_notes/chat-history/` holds the full transcript of the build session.

## Live

- https://amman.kynetropo.com, release recorded in `context.md`. Deploy: `bash deploy/deploy.sh` from this folder
  in Git Bash (key `~/.ssh/kyk_tailor_deploy`, pinned known_hosts in `D:\startup\kynetropo-portfolio\deploy\vps`).
- GitHub: https://github.com/processai2026-arch/shriamman, branch `build/erp-v1` (a PUBLIC repo).

## Standing rules (from the owner)

- The owner is the only decision-maker. Ask all open questions together, once.
- Deploy and push only when the owner says so; secret-scan before every push. Back up the live database before a
  deploy that runs migrations.
- Never touch other sites on the shared VPS (CommitClub, AI calls, kynetropo.com and the rest).
- `client-docs/` holds real Aadhaar, PAN and bank numbers: never commit, seed, or show it unmasked.
- Never put keys or passwords in files or chat; the owner pastes keys in the app's Settings.
- English UI only; no internal references (§, brief names, ADR) in customer-facing text. Tally terms.
- Free AI tiers only with demo data; real bills need a paid key or AI reading Off.
- Codex workers run only through `D:\codex\run-amman-worker.ps1` (account2 = processai2026), never directly.
- Android APK is parked by the owner: remind them it is pending when Amman work resumes.
- Update `context.md` with every change.
