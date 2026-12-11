# Agent correction flow

Use `develop` for the developer staging site and `build/erp-v1` for production. Start the correction worker from a release on `develop` so proposed fixes are based on the code running in staging.

## Report an issue

Sign in as the owner or super admin. Type **/correction-flow** in Agent chat, optionally followed by what happened. In **Talk**, say **“correction flow”** followed by the problem. You can also select **Report a problem → Record issue**, speak, and select **Stop recording**. The recorder uses the model selected under **Settings → AI assistant → Live voice**, shows the captions as you speak, and puts the text in the report. Review it and select **Save correction**. Use sample values in place of private data.

The report stores what happened, what you expected, the screen and a small amount of UI context. It stays linked to your conversation when one exists. The local worker receives the redacted description, answers and UI counts. It does not receive the full conversation, audio, uploaded documents or session credentials.

Use the wrench button in the Agent header to open **Corrections**. If the worker needs a decision, a question appears on the site while you are signed in. Answer it there to put the issue back in the queue. A completed correction links to staging. If a check or release fails, the issue stays visible and can be retried.

## Set up the reporting API

1. Apply migrations 022 and 023 with the reporting site's normal release process. Migration 023 separates issue recording from ordinary Talk sessions so it does not run ERP tools or add the report transcript to chat history.
2. Set `CORRECTION_STAGING_URL` to the separate staging origin. Use the same URL for the worker's `--stage-url`.
3. Set `CORRECTION_WORKER_TOKEN` to a dedicated random token of at least 32 characters. Keep the token in the reporting site's backend environment and in a private environment file on the local computer. The worker does not pass it to Codex or the staging adapter.

Each correction is assigned to one worker at a time. A stopped worker's lease expires after 35 minutes. The queue retries an expired assignment up to three attempts. Keep one worker per staging site and keep its state folder between restarts.

## Connect a staging adapter

Use a trusted executable on the local computer outside the application checkout. It must only be able to deploy to the separate staging environment. Configure it with staging credentials and a staging database. The production deploy script targets the mill's live site and is unsuitable for this purpose.

The worker starts the adapter from the verified candidate checkout and provides:

| Variable | Meaning |
|---|---|
| `AMMAN_STAGING_URL` | Configured staging origin |
| `AMMAN_STAGING_CHECKOUT` | Absolute path to the isolated candidate checkout, including its built frontend |
| `AMMAN_STAGING_RELEASE` | Full commit ID for that candidate |

The adapter installs or reuses the backend Composer dependencies on staging and uses the candidate's frontend build. Have it write the candidate SHA into the deployed backend's `RELEASE` file, as the standard app packaging already does. A release is only marked **Available on staging** once `/api/health` reports that SHA (or its short form) with a healthy database. Use the staging adapter's normal rollback procedure if it fails.

## Start the local worker

Prerequisites: Python 3.10+, Git, PHP CLI, Node/npm, the local Codex CLI with a signed-in account, and `pdftotext` if passing the requirements PDF. Run this on the local computer, with the worker token already loaded in its environment:

~~~bash
python3 scripts/correction_worker.py \
  --repo /path/to/shriamman \
  --base develop \
  --api-url https://reporting-site.example \
  --stage-url https://staging-site.example \
  --stage-command '["/path/to/deploy-amman-staging"]' \
  --requirements "/path/to/Shri Amman Dhall Mill - AI Personal Secretary Requirements.pdf"
~~~

- Add `--once` to claim at most one report. Without it, the worker checks for queued reports every five seconds while the computer and worker are running.
- Optionally pass `--codex-command` as a JSON argument array to select a local account launcher. It must accept the same arguments as `codex`.
- Optionally pass `--verify-command` as a JSON argument array for the staging regression suite. Built-in checks restrict the diff, lint changed PHP, type-check and build the frontend before the adapter can run.
- The initial `--base` is copied into private state. Successful corrections advance the staging history for later fixes. The app branch and other developers' worktrees stay separate. If the team resets staging onto a different app base, stop the worker and start it with a fresh private state directory and the intended `--base`.
- The private state folder defaults to `~/.local/state/shriamman-corrections`. It contains candidate checkouts and logs. Restrict access and remove completed scratch folders as appropriate. Keep the worker running in a terminal or as a local user service.

The worker gives Codex a disposable checkout, runs it with workspace write restrictions and disabled shell network access, and limits automatic stage candidates to app source and tests. Changes to migration, deploy, dependency or host configuration need a separate review.
