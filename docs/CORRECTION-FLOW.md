# Agent correction flow

Use `develop` for the developer staging site and `build/erp-v1` for production. Start the correction worker from a release on `develop` so proposed fixes are based on the code running in staging.

## Report an issue

Sign in as the owner or super admin. Type **/correction-flow** in Agent chat, optionally followed by what happened. In **Talk**, say **“correction flow”** followed by the problem. You can also select **Report a problem → Record issue**, speak, and select **Stop recording**. The recorder uses the model selected under **Settings → AI assistant → Live voice**, shows the captions as you speak, and puts the text in the report. Review it and select **Save correction**. Use sample values in place of private data.

The report stores what happened, what you expected, the screen and a small amount of UI context. It stays linked to your conversation when one exists. The local worker receives the redacted description, answers and UI counts. It does not receive the full conversation, audio, uploaded documents or session credentials.

Use the wrench button in the Agent header to open **Corrections**. If the worker needs a decision, a question appears on the site while you are signed in. Answer it there to put the issue back in the queue. A completed correction links to staging. If a check or release fails, the issue stays visible and can be retried.

## Ask for a capability the agent does not have

When the agent cannot do something, such as creating a stock item, it says so, names the screen where it is done and
offers to note it for the developers. Say "note it down" or answer yes. Describe how it should work if you like: the
questions to ask, what may be skipped, what the card shows and what is saved. The agent shows a **Capability request**
card. When you confirm it, the request joins the correction queue as an **Agent capability** item. Only the owner can
confirm one, because it starts a code change.

The worker handles it like a correction. Codex receives the request, your flow and the metadata guide. It adds the
capability the way the agent's other actions are built: a route action in `backend/src/Ai/Metadata/workflows.json`
when a screen's API already does the job, or the smallest backend route when none exists. Every write stays behind the
agent's approval card. Codex also adds a scenario test and your sentence to the eval. The same compulsory database tests
decide whether it reaches staging. A change that needs a migration or a new dependency comes back as a question
instead. The commit is titled "Add Agent capability N: …".

Each job starts from the app branch (`develop-purchase-workflow`) when that branch already holds what staging runs, so
Codex's deploy carries all committed work, not only its own change. After a successful deploy, the worker adds the
commit to the branch by fast-forward in `~/vscode/shriamman-purchase-workflow`, but only when that folder is on the
branch and has no uncommitted changes. Otherwise the summary says to merge it by hand from
`~/.local/state/shriamman-dallmill-test-corrections/history.git` (branch `corrections-staging`). Pushing to GitHub
stays with you. The other build PC's staging deploy refuses while staging runs a commit GitHub does not have.

## Set up the reporting API

1. Apply migrations 022 and 023 with the reporting site's normal release process. Migration 023 separates issue recording from ordinary Talk sessions so it does not run ERP tools or add the report transcript to chat history.
2. Set `CORRECTION_STAGING_URL` to the separate staging origin. Use the same URL for the worker's `--stage-url`.
3. Set `CORRECTION_WORKER_TOKEN` to a dedicated random token of at least 32 characters. Keep the token in the reporting site's backend environment and in a private environment file on the local computer. The worker does not pass it to Codex or the staging adapter.

Each correction is assigned to one worker at a time. While a correction runs, a continuous lease heartbeat renews the lease in the background (retrying transient errors within the lease TTL and stopping immediately if a `409` lease conflict occurs so another worker's state is never overwritten; database test subprocesses poll the stop flag so they terminate promptly on lease loss or shutdown). Closing the correction terminal returns an unfinished draft to the queue. If the connection is lost during shutdown, the lease expires after 35 minutes. When a staging deployment was already submitted, the next terminal checks the deployed release before starting more work. Keep one worker per staging site and keep its state folder between sessions.

## Connect a staging adapter

Use a trusted executable on the local computer outside the application checkout. It must only be able to deploy to the separate staging environment. Configure it with staging credentials and a staging database. The production deploy script targets the mill's live site and is unsuitable for this purpose.

The worker starts the adapter from the verified candidate checkout and provides:

| Variable | Meaning |
|---|---|
| `AMMAN_STAGING_URL` | Configured staging origin |
| `AMMAN_STAGING_CHECKOUT` | Absolute path to the isolated candidate checkout, including its built frontend |
| `AMMAN_STAGING_RELEASE` | Full commit ID for that candidate |

The adapter installs or reuses the backend Composer dependencies on staging and uses the candidate's frontend build. Have it write the candidate SHA into the deployed backend's `RELEASE` file, as the standard app packaging already does. A release is only marked **Available on staging** once `/api/health` reports that SHA (or its short form) with a healthy database. Use the staging adapter's normal rollback procedure if it fails.

## Open a correction terminal

On this computer the queue terminal is `amman-corrections <account>`. The account is one of the four Codex accounts:
`personal`, `poiuhjkl0197@gmail.com`, `client1` or `client2`. Whichever you open, it resumes the same full-context
project conversation and works only on the queue: the oldest correction or capability request first, one at a time,
each in a fresh copy of that conversation and a disposable checkout. When an account reaches its Codex usage limit,
close the terminal and open it with another account; the unfinished item goes back to the queue. Only one terminal
may run at a time. The terminal prints "Opening Codex …" first. Codex opens without its start-up update question,
because picking "Update now" there would close the queue terminal. When Codex closes, the terminal says so and stops
the worker. A typo in the account name (for example `client11`) only prints the list of accounts.


On the configured development computer, run `amman-corrections <cx-account>` in a terminal. The launcher resumes the same project conversation with the account you select. Close the session and run the launcher with another CX account to continue from the last saved turn. Reports can be submitted anytime. They are processed while the conversation is open through this launcher. If the selected account reaches its Codex usage limit during a correction, the report goes back into the queue.

Use the launcher for this conversation so it can carry the latest saved history across account switches. It transfers only this conversation. Each account keeps its own sign-in. If the launcher detects edits to a previously synchronized copy, it preserves both histories and asks you to resolve the divergence. Each correction starts from the saved conversation context and runs in an isolated checkout.

To configure another development computer, install Python 3.10+, Git, PHP CLI with `pdo_pgsql`, the PostgreSQL server programs (`initdb`, `pg_ctl`), Node/npm, the Codex CLI with a signed-in account, and `pdftotext` if using the requirements PDF. The database tests also need PHP `mbstring` and `SimpleXML`. If they are not installed (`php8.3-mbstring`, `php8.3-xml`), put the Symfony mbstring polyfill in `~/.local/share/shriamman-test-php/polyfill-mbstring` and `simplexml.so` in `~/.local/share/shriamman-test-php/ext`, or pass another folder with `--test-support`. Load the private worker token into the environment and run the terminal launcher with your site's configuration.

~~~bash
python3 scripts/correction_worker.py \
  --repo /path/to/shriamman \
  --base develop \
  --api-url https://reporting-site.example \
  --stage-url https://staging-site.example \
  --stage-command '["/path/to/deploy-amman-staging"]' \
  --codex-command '["cx","personal"]' \
  --context-session 01234567-89ab-cdef-0123-456789abcdef \
  --requirements "/path/to/Shri Amman Dhall Mill - AI Personal Secretary Requirements.pdf"
~~~

- Use `--codex-command` to select a local account launcher that accepts Codex CLI arguments. The default is `["codex"]`.
- For sequential account switching, use the same `--context-session` and `--state-dir` each time. Set `--context-home` to the selected launcher's Codex home and `--initial-context-home` to the Codex home with the original conversation. Both flags are optional for a single account.
- Optionally pass `--verify-command` as a JSON argument array for an extra project check, `--no-deploy` for a review-only run (verifies and stores the candidate ref without invoking the staging adapter), or `--allow-sensitive` only when an explicit human review permits touching sensitive auth/accounting/migration/deploy paths (`SENSITIVE_PATHS` otherwise fails the run for review instead of auto-deploying). Built-in checks restrict the diff, scan for secrets, lint changed PHP, run `meta_check.php` and `agent_eval.php --check`, run frontend `tsc`, `npm run check:live` and Vite build inside an isolated `HOME` (with `CODEX_HOME` stripped), and run the database tests before the adapter can run.
- The initial `--base` is copied into private state. Each run commits to its own isolated candidate ref first; `corrections-staging` advances **only** after verification and staging deployment succeed, so failed candidates never pollute later runs. The app branch and other developers' worktrees stay separate. If the team resets staging onto a different app base, stop the worker and start it with a fresh private state directory and the intended `--base`.
- The private state folder defaults to `~/.local/state/shriamman-corrections`. It contains candidate checkouts and logs, including `terminal-worker.log`. Keep it private.

The worker gives Codex a disposable checkout, runs it with workspace write restrictions and disabled shell network access, and limits automatic stage candidates to app source and tests. Changes to migration, deploy, dependency, auth, accounting or host configuration (`SENSITIVE_PATHS`) are blocked by default unless `--allow-sensitive` is explicitly passed after review.

## Database tests (compulsory)

Codex's sandbox cannot reach a database, so the worker runs the database tests itself, outside the sandbox. No setting turns them off.

1. Before Codex starts, the worker runs every `backend/tests/*_scenarios.php` on the untouched staging release. This baseline records how many scenarios pass in each file and snapshots the baseline test files.
2. After Codex's fix passes the lint, metadata, eval, secret-scan and frontend checks, the worker creates a fresh, throwaway PostgreSQL cluster. It has no TCP port, and its socket is in a private temporary folder. The worker applies every migration, seeds the test logins and runs every scenario file again—checking both the candidate's tests and an immutable overlay of the baseline test files so Codex cannot weaken or skip existing assertions. The cluster is deleted afterwards.
3. The fix goes to staging only if every scenario passes, no scenario file is removed and no file has fewer passing scenarios than the baseline. The staged summary and the commit message give the number of scenarios that passed.
4. If the tests fail, Codex gets one repair round with the failing lines. If they still fail, the correction is marked failed with those lines and is not deployed. The full output is in `tests.log` and `baseline-tests.log` in the correction's state folder.

To run the same suite by hand on any checkout: `python3 scripts/db_scenarios.py /path/to/checkout`.
